#!/usr/bin/env php
<?php
/**
 * rules_generator.php
 * Adaptasi dari scripts/generate_rules.php pada repositori Snuffleupagus.
 * Memindai kode aplikasi lalu menghasilkan aturan allow berbasis nama berkas
 * dan hash SHA-256, diikuti aturan drop untuk daftar fungsi berbahaya.
 * 
 * Mode symlink:
 * php rules_generator.php \
 *   --php-version=7.4,8.4 --sapi-name=cli,fpm /var/www/aplikasi
 * menghasilkan berkas di /etc/snuffleupagus/rules/ dan membuat symlink ke
 * /etc/snuffleupagus/<versi>/<sapi>/.
 * 
 * Mode berkas tunggal:
 * php rules_generator.php --php-version=7.4 \
 *   --output=/tmp/10-aplikasi.rules /var/www/aplikasi
 */

function usage(): void
{
    $name = basename($_SERVER['argv'][0] ?? 'rules_generator.php');
    fwrite(STDOUT, "Usage: php $name [options] <folder>\n\n");
    fwrite(STDOUT, "Options:\n");
    fwrite(STDOUT, "      --php-version=LIST     Versi PHP target, pisahkan koma (mis. 7.4,8.4)\n");
    fwrite(STDOUT, "      --sapi-name=LIST       SAPI target, pisahkan koma (mis. cli,fpm,cgi)\n");
    fwrite(STDOUT, "      --rules-dir=DIR        Direktori aturan terpusat (default: /etc/snuffleupagus/rules)\n");
    fwrite(STDOUT, "      --base-dir=DIR         Direktori dasar Snuffleupagus (default: /etc/snuffleupagus)\n");
    fwrite(STDOUT, "      --name=FILE            Nama symlink di direktori versi/SAPI (default: 10-aplikasi.rules)\n");
    fwrite(STDOUT, "  -o, --output=FILE          Tulis satu berkas ke FILE tanpa membuat symlink\n");
    fwrite(STDOUT, "      --without-hash      Jangan sertakan .hash(sha256)\n");
    fwrite(STDOUT, "      --with-drop         Sertakan juga aturan .drop() (default: hanya .allow())\n");
    fwrite(STDOUT, "  -h, --help                 Tampilkan bantuan\n");
}

function php_version_to_id(string $version): int
{
    if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?$/', $version, $matches)) {
        fwrite(STDERR, "Format versi PHP tidak valid: $version (contoh: 7.4 atau 8.4)\n");
        exit(1);
    }

    return ((int)$matches[1]) * 10000 + ((int)$matches[2]) * 100;
}

function blacklist_functions(int $phpVersionId): array
{
    $functions = [
        'shell_exec', 'exec', 'passthru', 'php_uname', 'popen',
        'posix_kill', 'posix_mkfifo', 'posix_setpgid', 'posix_setsid', 'posix_setuid',
        'posix_setgid', 'posix_uname', 'proc_close', 'proc_nice', 'proc_open',
        'proc_terminate', 'proc_get_status', 'dl', 'pcntl_exec', 'pcntl_fork', 'system',
        'curl_exec', 'curl_multi_exec', 'function_exists',
    ];

    if ($phpVersionId < 80000) {
        $functions[] = 'assert';
    }

    return array_values(array_unique($functions));
}

function find_previous_token(array $tokens, int $pos): ?int
{
    for ($i = $pos - 1; $i >= 0; $i--) {
        $token = $tokens[$i];

        if (is_array($token)) {
            if ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                continue;
            }

            return $token[0];
        }

        if (trim($token) === '') {
            continue;
        }

        return null;
    }

    return null;
}

function escape_rule_string(string $value): string
{
    return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
}

function option_values(array $options, string $name, ?string $alias = null): array
{
    $raw = $options[$name] ?? null;
    if ($alias !== null && isset($options[$alias])) {
        $aliasRaw = $options[$alias];
        $raw = $raw === null ? $aliasRaw : array_merge((array)$raw, (array)$aliasRaw);
    }

    if ($raw === null) {
        return [];
    }

    $values = [];
    foreach ((array)$raw as $item) {
        foreach (explode(',', (string)$item) as $value) {
            $value = trim($value);
            if ($value !== '') {
                $values[$value] = true;
            }
        }
    }

    return array_keys($values);
}

function relative_path(string $fromDir, string $toPath): string
{
    $from = explode('/', trim(str_replace('\\', '/', $fromDir), '/'));
    $to = explode('/', trim(str_replace('\\', '/', $toPath), '/'));

    while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
        array_shift($from);
        array_shift($to);
    }

    return str_repeat('../', count($from)) . implode('/', $to);
}

function scan_occurrences(string $sourceDir, array $extensions, array $candidateFunctions): array
{
    $files = [];
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $extension = strtolower(pathinfo($file->getPathname(), PATHINFO_EXTENSION));
            if (in_array($extension, $extensions, true)) {
                $files[] = $file->getPathname();
            }
        }
    } catch (UnexpectedValueException $e) {
        fwrite(STDERR, "Gagal membaca direktori $sourceDir: " . $e->getMessage() . "\n");
        exit(1);
    }
    sort($files);

    $ignoredPrevTokens = [T_FUNCTION, T_DOUBLE_COLON, T_OBJECT_OPERATOR];
    if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
        $ignoredPrevTokens[] = T_NULLSAFE_OBJECT_OPERATOR;
    }

    $occurrences = [];
    foreach ($files as $filename) {
        $content = file_get_contents($filename);
        if ($content === false) {
            fwrite(STDERR, "Peringatan: gagal membaca $filename, dilewati.\n");
            continue;
        }

        $hash = hash('sha256', $content);
        $tokens = token_get_all($content);

        foreach ($tokens as $pos => $token) {
            if (!is_array($token)) {
                continue;
            }

            $functionName = strtolower(ltrim($token[1], '\\'));
            if (!isset($candidateFunctions[$functionName])) {
                continue;
            }

            $prevToken = find_previous_token($tokens, $pos);
            if ($prevToken !== null && in_array($prevToken, $ignoredPrevTokens, true)) {
                continue;
            }

            $occurrences[] = [
                'function' => $functionName,
                'filename' => $filename,
                'hash' => $hash,
            ];
        }
    }

    return $occurrences;
}

function build_rules(
    array $occurrences,
    array $blacklist,
    string $phpVersionLabel,
    string $sourceDir,
    bool $useHash,
    bool $withDrop,
    ?string $sapiName
): string {
    $lines = [
        '# Dibuat otomatis oleh rules_generator.php; jangan diedit manual.',
        '# Direktori sumber: ' . $sourceDir,
        '# Target PHP: ' . $phpVersionLabel,
    ];

    if ($sapiName !== null) {
        $lines[] = '# Target SAPI: ' . $sapiName;
    }

    $allowRules = [];
    foreach ($occurrences as $occurrence) {
        if (!in_array($occurrence['function'], $blacklist, true)) {
            continue;
        }

        $hash = $useHash ? '.hash("' . $occurrence['hash'] . '")' : '';
        $rule = 'sp.disable_function.function("' . $occurrence['function'] . '")'
            . '.filename("' . escape_rule_string($occurrence['filename']) . '")'
            . $hash . '.allow();';
        $allowRules[$rule] = true;
    }

    foreach (array_keys($allowRules) as $rule) {
        $lines[] = $rule;
    }

    if ($withDrop) {
        foreach ($blacklist as $functionName) {
            $lines[] = 'sp.disable_function.function("' . $functionName . '").drop();';
        }
    }

    return implode("\n", $lines) . "\n";
}

$options = getopt('ho:', [
    'help',
    'output:',
    'php-version:',
    'sapi-name:',
    'sapi:',
    'rules-dir:',
    'base-dir:',
    'name:',
    'without-hash',
    'with-drop',
]);

if (isset($options['h']) || isset($options['help'])) {
    usage();
    exit(0);
}

if ($argc < 2) {
    usage();
    exit(1);
}

$target = $argv[$argc - 1];
if ($target === '' || $target[0] === '-') {
    usage();
    exit(1);
}

$sourceDir = realpath($target);
if ($sourceDir === false || !is_dir($sourceDir)) {
    fwrite(STDERR, "Direktori sumber tidak ditemukan: $target\n");
    exit(1);
}

$outputFile = null;
if (isset($options['output'])) {
    $outputFile = (string)$options['output'];
}
if (isset($options['o'])) {
    $outputFile = (string)$options['o'];
}

$phpVersions = option_values($options, 'php-version');
$sapis = option_values($options, 'sapi-name', 'sapi');

if ($outputFile !== null && $sapis !== []) {
    fwrite(STDERR, "--output tidak dapat digabung dengan --sapi-name.\n");
    exit(1);
}

$symlinkMode = $sapis !== [];
if ($symlinkMode && $phpVersions === []) {
    fwrite(STDERR, "Mode symlink membutuhkan --php-version dan --sapi-name sekaligus.\n");
    exit(1);
}

$useHash = !isset($options['without-hash']);
$withDrop = isset($options['with-drop']);

if (!$symlinkMode) {
    if ($outputFile !== null) {
        $outputDir = dirname($outputFile);
        if (!is_dir($outputDir) || !is_writable($outputDir)) {
            fwrite(STDERR, "Direktori keluaran tidak dapat ditulis: $outputDir\n");
            exit(1);
        }
    }

    if ($phpVersions !== []) {
        $phpVersionLabel = $phpVersions[0];
    } else {
        $phpVersionLabel = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    }
    $phpVersionId = php_version_to_id($phpVersionLabel);
    $blacklist = blacklist_functions($phpVersionId);

    $candidateFunctions = array_flip($blacklist);
    $occurrences = scan_occurrences($sourceDir, ['php', 'php7', 'php5', 'inc'], $candidateFunctions);
    $output = build_rules(
        $occurrences,
        $blacklist,
        $phpVersionLabel,
        $sourceDir,
        $useHash,
        $withDrop,
        null
    );

    if ($outputFile !== null) {
        if (file_put_contents($outputFile, $output) === false) {
            fwrite(STDERR, "Gagal menulis berkas aturan: $outputFile\n");
            exit(1);
        }
        @chmod($outputFile, 0644);
        fwrite(STDOUT, "Aturan ditulis ke $outputFile\n");
    } else {
        fwrite(STDOUT, $output);
    }
    exit(0);
}

$rulesDir = isset($options['rules-dir'])
    ? rtrim((string)$options['rules-dir'], '/')
    : '/etc/snuffleupagus/rules';
$baseDir = isset($options['base-dir'])
    ? rtrim((string)$options['base-dir'], '/')
    : '/etc/snuffleupagus';
$ruleName = isset($options['name'])
    ? basename((string)$options['name'])
    : '10-aplikasi.rules';

if (!preg_match('/^[A-Za-z0-9._-]+\.rules$/', $ruleName)) {
    fwrite(STDERR, "Nama berkas aturan tidak valid: $ruleName\n");
    exit(1);
}
if (!is_dir($rulesDir) || !is_writable($rulesDir)) {
    fwrite(STDERR, "Direktori aturan terpusat tidak dapat ditulis: $rulesDir\n");
    exit(1);
}

$ruleStem = preg_replace('/\.rules$/', '', $ruleName);
$allBlacklists = [];
$allCandidates = [];
foreach ($phpVersions as $version) {
    if (!preg_match('/^\d+\.\d+(?:\.\d+)?$/', $version)) {
        fwrite(STDERR, "Versi PHP tidak valid untuk path: $version\n");
        exit(1);
    }
    $versionId = php_version_to_id($version);
    $blacklist = blacklist_functions($versionId);
    $allBlacklists[$version] = [$versionId, $blacklist];
    foreach ($blacklist as $functionName) {
        $allCandidates[$functionName] = true;
    }
}
foreach ($sapis as $sapi) {
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $sapi)) {
        fwrite(STDERR, "Nama SAPI tidak valid: $sapi\n");
        exit(1);
    }
}

$occurrences = scan_occurrences($sourceDir, ['php', 'php7', 'php5', 'inc'], $allCandidates);

foreach ($phpVersions as $version) {
    list($versionId, $blacklist) = $allBlacklists[$version];

    foreach ($sapis as $sapi) {
        $sapiDir = $baseDir . '/' . $version . '/' . $sapi;
        if (!is_dir($sapiDir)) {
            fwrite(STDERR, "Peringatan: direktori $sapiDir tidak ada, $version/$sapi dilewati.\n");
            continue;
        }

        $centralFile = $rulesDir . '/' . $ruleStem . '-' . $version . '-' . $sapi . '.rules';
        $output = build_rules(
            $occurrences,
            $blacklist,
            $version,
            $sourceDir,
            $useHash,
            $withDrop,
            $sapi
        );

        if (file_put_contents($centralFile, $output) === false) {
            fwrite(STDERR, "Gagal menulis berkas aturan: $centralFile\n");
            exit(1);
        }
        @chmod($centralFile, 0644);

        $linkPath = $sapiDir . '/' . $ruleName;
        if (is_link($linkPath) || is_file($linkPath)) {
            unlink($linkPath);
        } elseif (file_exists($linkPath)) {
            fwrite(STDERR, "Tidak dapat mengganti $linkPath (bukan berkas/symlink).\n");
            exit(1);
        }

        $linkTarget = relative_path($sapiDir, $centralFile);
        if (!symlink($linkTarget, $linkPath)) {
            fwrite(STDERR, "Gagal membuat symlink: $linkPath -> $linkTarget\n");
            exit(1);
        }

        fwrite(
            STDOUT,
            "Aturan ditulis ke $centralFile; symlink $linkPath -> $linkTarget\n"
        );
    }
}
