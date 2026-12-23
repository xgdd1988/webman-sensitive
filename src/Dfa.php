<?php
declare(strict_types=1);

namespace isszz\sensitive;

use RuntimeException;

/**
 * 紧凑二进制 DFA 词库（CSR 格式）。
 *
 * 布局：header(19B) + offsets(uint32*(S+1)) + charIds(uint16*E)
 *       + nextStates(uint32*E) + isEnd位图 + charTable(len+utf8)*
 * 词树在离线阶段编译一次，运行时只读查表，不构建 PHP 对象树。
 */
class Dfa
{
    public const MAGIC = 'ISDF';
    public const VERSION = 1;
    private const HEADER = 'a4C3N3';
    private const HEADER_SIZE = 19;

    private string $data;
    private int $charCount;
    private int $stateCount;
    private int $edgeCount;
    private int $offsetsBase;
    private int $charIdsBase;
    private int $nextStatesBase;
    private int $endBase;
    private int $charTableBase;

    /** @var array<string, int> */
    private array $charToId = [];

    /** @var array<int, array<int, int>> 高出度状态的直接转义表 */
    private array $fastMap = [];

    public function __construct(string $file)
    {
        $data = @file_get_contents($file);
        if ($data === false || strlen($data) < self::HEADER_SIZE) {
            throw new RuntimeException('Cannot read DFA file: ' . $file);
        }

        $header = unpack('a4magic/Cversion/Cr1/Cr2/NcharCount/NstateCount/NedgeCount', substr($data, 0, self::HEADER_SIZE));
        if ($header === false || $header['magic'] !== self::MAGIC || $header['version'] !== self::VERSION) {
            throw new RuntimeException('Invalid DFA file header: ' . $file);
        }

        $this->data = $data;
        $this->charCount = $header['charCount'];
        $this->stateCount = $header['stateCount'];
        $this->edgeCount = $header['edgeCount'];

        $pos = self::HEADER_SIZE;
        $this->offsetsBase = $pos;
        $pos += ($this->stateCount + 1) * 4;
        $this->charIdsBase = $pos;
        $pos += $this->edgeCount * 2;
        $this->nextStatesBase = $pos;
        $pos += $this->edgeCount * 4;
        $this->endBase = $pos;
        $pos += (int) ceil($this->stateCount / 8);
        $this->charTableBase = $pos;

        $length = strlen($this->data);
        for ($id = 1; $id <= $this->charCount; $id++) {
            if ($pos >= $length) {
                throw new RuntimeException('Truncated DFA char table: ' . $file);
            }
            $byteLen = ord($this->data[$pos++]);
            $this->charToId[substr($this->data, $pos, $byteLen)] = $id;
            $pos += $byteLen;
        }

    }

    public static function defaultFile(): string
    {
        if (function_exists('runtime_path')) {
            return runtime_path() . DIRECTORY_SEPARATOR . 'sensitive' . DIRECTORY_SEPARATOR . 'SensitiveWord.dfa';
        }

        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'isszz-sensitive-SensitiveWord.dfa';
    }

    public static function compile(string $wordFile, string $outputFile): array
    {
        if (!is_file($wordFile)) {
            throw new RuntimeException('Word file not found: ' . $wordFile);
        }

        $handle = fopen($wordFile, 'r');
        if (!$handle) {
            throw new RuntimeException('Read file failed: ' . $wordFile);
        }

        $charMap = [];
        $idToChar = [];
        $nextCid = 1;
        $maxState = 0;
        $trans = [0 => []];
        $end = [];

        while (!feof($handle)) {
            $line = fgets($handle);
            if (!is_string($line)) {
                continue;
            }
            $word = trim(str_replace(['\'', ' ', PHP_EOL, ','], '', $line));
            if ($word === '') {
                continue;
            }
            $state = 0;
            foreach (mb_str_split($word, 1, 'UTF-8') as $ch) {
                if (isset($charMap[$ch])) {
                    $cid = $charMap[$ch];
                } else {
                    $cid = $charMap[$ch] = $nextCid;
                    $idToChar[$cid] = $ch;
                    $nextCid++;
                }
                if (!isset($trans[$state][$cid])) {
                    $trans[$state][$cid] = ++$maxState;
                    $trans[$maxState] = [];
                }
                $state = $trans[$state][$cid];
            }
            $end[$state] = true;
        }
        fclose($handle);

        $charCount = $nextCid - 1;
        if ($charCount > 65535) {
            throw new RuntimeException('Too many unique characters for uint16 char ids: ' . $charCount);
        }
        if ($maxState > 4294967294) {
            throw new RuntimeException('Too many states for uint32 state ids: ' . $maxState);
        }

        $stateCount = $maxState + 1;
        $offsets = [0];
        $charIds = [];
        $nextStates = [];
        for ($s = 0; $s < $stateCount; $s++) {
            $edges = $trans[$s];
            ksort($edges, SORT_NUMERIC);
            foreach ($edges as $cid => $ns) {
                $charIds[] = $cid;
                $nextStates[] = $ns;
            }
            $offsets[] = count($charIds);
        }
        $edgeCount = count($charIds);

        $bin = pack(self::HEADER, self::MAGIC, self::VERSION, 0, 0, $charCount, $stateCount, $edgeCount)
            . pack('N*', ...$offsets)
            . ($edgeCount > 0 ? pack('n*', ...$charIds) : '')
            . ($edgeCount > 0 ? pack('N*', ...$nextStates) : '');

        $endBits = str_repeat("\0", (int) ceil($stateCount / 8));
        foreach (array_keys($end) as $s) {
            $endBits[$s >> 3] = chr(ord($endBits[$s >> 3]) | (1 << ($s & 7)));
        }
        $bin .= $endBits;

        $charTable = '';
        for ($id = 1; $id <= $charCount; $id++) {
            $ch = $idToChar[$id];
            $charTable .= chr(strlen($ch)) . $ch;
        }
        $bin .= $charTable;

        $dir = dirname($outputFile);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create directory: ' . $dir);
        }
        $tmp = $outputFile . '.tmp.' . getmypid();
        if (file_put_contents($tmp, $bin) === false) {
            @unlink($tmp);
            throw new RuntimeException('Cannot write DFA file: ' . $outputFile);
        }
        if (!@rename($tmp, $outputFile)) {
            if (is_file($outputFile)) {
                @unlink($outputFile);
            }
            if (!@rename($tmp, $outputFile)) {
                @unlink($tmp);
                throw new RuntimeException('Cannot replace DFA file: ' . $outputFile);
            }
        }

        return [
            'file' => $outputFile,
            'bytes' => strlen($bin),
            'states' => $stateCount,
            'edges' => $edgeCount,
            'chars' => $charCount,
            'words' => count($end),
        ];
    }

    /**
     * 确保 DFA 产物存在且不旧于词库；缺失或词库更新时自动重建。
     * 多进程并发启动时通过 flock 排他锁与锁内二次检查避免重复编译。
     */
    public static function ensureCompiled(string $wordFile, string $outputFile): bool
    {
        if (!is_file($wordFile)) {
            return false;
        }

        clearstatcache(true, $wordFile);
        $wordMtime = @filemtime($wordFile);
        if (self::isFresh($outputFile, $wordMtime)) {
            return true;
        }

        $dir = dirname($outputFile);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return false;
        }

        $lockFile = $outputFile . '.lock';
        $fp = @fopen($lockFile, 'c');
        if ($fp === false) {
            return false;
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                return false;
            }
            if (self::isFresh($outputFile, $wordMtime)) {
                return true;
            }
            if (!self::compileInSubprocess($wordFile, $outputFile)) {
                self::compile($wordFile, $outputFile);
            }
            return true;
        } catch (Throwable $e) {
            error_log('[isszz/sensitive] DFA compile failed, fallback to text mode: ' . $e->getMessage());
            return false;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * 在短命 PHP 子进程中执行编译，使编译期临时数组随子进程退出即释放，
     * 避免常驻 worker 工作集出现约 60MB 的首次编译抖动。
     * 返回 false 表示无法使用子进程（如 exec 被禁用或子进程失败），由调用方回退进程内编译。
     */
    private static function compileInSubprocess(string $wordFile, string $outputFile): bool
    {
        $script = realpath(__DIR__ . '/../bin/compile.php');
        $php = PHP_BINARY;
        if ($script === false || !is_file($script) || $php === '' || !function_exists('exec')) {
            return false;
        }

        $devNull = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $cmd = implode(' ', [
            escapeshellarg($php),
            escapeshellarg($script),
            '--quiet',
            escapeshellarg($wordFile),
            escapeshellarg($outputFile),
            '2>' . $devNull,
        ]);

        $output = [];
        $exitCode = 0;
        @exec($cmd, $output, $exitCode);

        if ($exitCode !== 0) {
            error_log('[isszz/sensitive] DFA subprocess compile failed (exit ' . $exitCode . '), fallback to in-process compile');
            return false;
        }

        return self::isFresh($outputFile, @filemtime($wordFile));
    }

    private static function isFresh(string $outputFile, int|false $wordMtime): bool
    {
        clearstatcache(true, $outputFile);
        if (!is_file($outputFile)) {
            return false;
        }
        $dfaMtime = @filemtime($outputFile);
        if ($wordMtime === false || $dfaMtime === false) {
            return false;
        }

        return $wordMtime <= $dfaMtime;
    }

    public function charId(string $char): int
    {
        return $this->charToId[$char] ?? -1;
    }

    /** @return array<string, int> */
    public function charMap(): array
    {
        return $this->charToId;
    }

    public function endBits(): string
    {
        return substr($this->data, $this->endBase, (int) ceil($this->stateCount / 8));
    }

    public function transition(int $state, int $charId): int
    {
        if (isset($this->fastMap[$state])) {
            return $this->fastMap[$state][$charId] ?? -1;
        }
        if ($this->buildFastMapForState($state)) {
            return $this->fastMap[$state][$charId] ?? -1;
        }

        $d = $this->data;
        $o = $this->offsetsBase + $state * 4;
        $from = (ord($d[$o]) << 24) | (ord($d[$o + 1]) << 16) | (ord($d[$o + 2]) << 8) | ord($d[$o + 3]);
        $o += 4;
        $to = (ord($d[$o]) << 24) | (ord($d[$o + 1]) << 16) | (ord($d[$o + 2]) << 8) | ord($d[$o + 3]);

        $charBase = $this->charIdsBase;
        $nextBase = $this->nextStatesBase;
        $lo = $from;
        $hi = $to - 1;

        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            $p = $charBase + $mid * 2;
            $cid = (ord($d[$p]) << 8) | ord($d[$p + 1]);
            if ($cid === $charId) {
                $p = $nextBase + $mid * 4;
                return (ord($d[$p]) << 24) | (ord($d[$p + 1]) << 16) | (ord($d[$p + 2]) << 8) | ord($d[$p + 3]);
            }
            if ($cid < $charId) {
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }

        return -1;
    }

    public function isEnd(int $state): bool
    {
        return (ord($this->data[$this->endBase + ($state >> 3)]) & (1 << ($state & 7))) !== 0;
    }

    public function stats(): array
    {
        return [
            'bytes' => strlen($this->data),
            'states' => $this->stateCount,
            'edges' => $this->edgeCount,
            'chars' => $this->charCount,
        ];
    }

    private function buildFastMapForState(int $state): bool
    {
        $d = $this->data;
        $o = $this->offsetsBase + $state * 4;
        $from = (ord($d[$o]) << 24) | (ord($d[$o + 1]) << 16) | (ord($d[$o + 2]) << 8) | ord($d[$o + 3]);
        $o += 4;
        $to = (ord($d[$o]) << 24) | (ord($d[$o + 1]) << 16) | (ord($d[$o + 2]) << 8) | ord($d[$o + 3]);
        if ($to - $from <= 16) {
            return false;
        }

        $map = [];
        $charBase = $this->charIdsBase;
        $nextBase = $this->nextStatesBase;
        for ($p = $from; $p < $to; $p++) {
            $cp = $charBase + $p * 2;
            $cid = (ord($d[$cp]) << 8) | ord($d[$cp + 1]);
            $np = $nextBase + $p * 4;
            $map[$cid] = (ord($d[$np]) << 24) | (ord($d[$np + 1]) << 16) | (ord($d[$np + 2]) << 8) | ord($d[$np + 3]);
        }
        $this->fastMap[$state] = $map;

        return true;
    }

    private function readUint32(int $offset): int
    {
        $d = $this->data;
        return (ord($d[$offset]) << 24) | (ord($d[$offset + 1]) << 16) | (ord($d[$offset + 2]) << 8) | ord($d[$offset + 3]);
    }
}
