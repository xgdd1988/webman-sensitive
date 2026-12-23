<?php
declare (strict_types = 1);

namespace isszz\sensitive;

use Webman\Bootstrap as WebmanBootstrap;
use Workerman\Worker;

class Bootstrap implements WebmanBootstrap
{
    protected static ?\isszz\sensitive\Sensitive $_instance = null;

    public static function start(?Worker $worker)
    {
        // 先确保词库文件存在，再实例化 Sensitive（原顺序相反，首次启动会抛 SensitiveException）
        $file = config_path('plugin') . DIRECTORY_SEPARATOR .'isszz'. DIRECTORY_SEPARATOR .'webman-sensitive'. DIRECTORY_SEPARATOR .'SensitiveWord.txt';
        clearstatcache(true, $file);
        if (!is_file($file)) {
            static::copyDefaultThesaurus($file);
        }

        if ($worker) {
            static::$_instance = new \isszz\sensitive\Sensitive;
        }
    }

    /**
     * 并发安全地复制包内默认词库：flock 排他锁 + 锁内二次检查 + 临时文件原子替换。
     */
    protected static function copyDefaultThesaurus(string $file): void
    {
        $sensitiveWordFile = __DIR__ . DIRECTORY_SEPARATOR .'config'. DIRECTORY_SEPARATOR .'SensitiveWord.txt';
        $path = dirname($file);
        if (!is_dir($path) && !@mkdir($path, 0777, true) && !is_dir($path)) {
            throw new SensitiveException('Failed to create thesaurus directory: '. $path, 5);
        }

        $fp = @fopen($file . '.lock', 'c');
        if ($fp === false || !flock($fp, LOCK_EX)) {
            // 无法加锁时退化为直接复制，保持原行为
            if ($fp !== false) {
                fclose($fp);
            }
            if (!static::doCopy($sensitiveWordFile, $file)) {
                throw new SensitiveException('Failed to copy thesaurus. Please manually copy "'. $sensitiveWordFile .'" to "'. $file .'" manually.', 5);
            }
            return;
        }

        try {
            clearstatcache(true, $file);
            if (!is_file($file) && !static::doCopy($sensitiveWordFile, $file)) {
                throw new SensitiveException('Failed to copy thesaurus. Please manually copy "'. $sensitiveWordFile .'" to "'. $file .'" manually.', 5);
            }
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * 先写带 PID 的临时文件再原子替换，避免其他进程读到半截词库。
     */
    protected static function doCopy(string $source, string $target): bool
    {
        $tmp = $target . '.tmp.' . getmypid();
        if (!@copy($source, $tmp)) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $target)) {
            if (is_file($target)) {
                clearstatcache(true, $target);
                @unlink($target);
            }
            if (!@rename($tmp, $target)) {
                @unlink($tmp);
                return false;
            }
        }
        return true;
    }

    public static function instance(): ?\isszz\sensitive\Sensitive
    {
        return static::$_instance;
    }

    public static function __callStatic($name, $arguments)
    {
        return static::instance()->{$name}(... $arguments);
    }
}
