<?php
declare(strict_types=1);

use isszz\sensitive\Dfa;

$autoload = dirname(__DIR__, 3) . '/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
} else {
    require_once __DIR__ . '/../src/Dfa.php';
}

$args = array_slice($argv, 1);
$quiet = in_array('--quiet', $args, true);
$args = array_values(array_filter($args, static fn($a) => $a !== '--quiet'));
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo "Usage: php bin/compile.php [wordFile] [outputFile]\n";
    echo "Default wordFile: config/plugin/isszz/webman-sensitive/SensitiveWord.txt\n";
    echo "Default outputFile: runtime/sensitive/SensitiveWord.dfa\n";
    exit(0);
}

$wordFile = $args[0] ?? null;
if ($wordFile === null) {
    foreach ([
        getcwd() . '/config/plugin/isszz/webman-sensitive/SensitiveWord.txt',
        __DIR__ . '/../src/config/SensitiveWord.txt',
    ] as $candidate) {
        if (is_file($candidate)) {
            $wordFile = $candidate;
            break;
        }
    }
}

if ($wordFile === null) {
    fwrite(STDERR, "词库文件未找到，请传入词库路径作为第一个参数\n");
    exit(1);
}

$outputFile = $args[1] ?? Dfa::defaultFile();

try {
    $stat = Dfa::compile($wordFile, $outputFile);
} catch (Throwable $e) {
    fwrite(STDERR, '编译失败: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

if (!$quiet) {
    printf(
        "编译完成: %s\n词条=%d 状态=%d 转移=%d 字符=%d 大小=%.2fMB\n",
        $stat['file'],
        $stat['words'],
        $stat['states'],
        $stat['edges'],
        $stat['chars'],
        $stat['bytes'] / 1048576
    );
}
