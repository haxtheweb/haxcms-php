<?php

// The gzipped tar half of ctx->archive (spec/13) for the PHP contexts here (bridge.php, TestCtx.php). The same reader as
// harness/tar.mjs, and as HAXCMSPluginTar in haxcms-php.
class HarnessTar
{
    const BLOCK = 512;
    // what is read of the file at a time; gzip can make at most about 1000 times as much of it
    const STEP = 16384;
    // everything a tar expands to, whether asked for or passed over
    const MAX_BYTES = 4294967296;
    const RATIO_FLOOR = 1048576;
    // a long name or a pax header is a few hundred bytes
    const MAX_META = 65536;

    private $opts;
    private $entry;
    private $stop;
    private $ended = false; // the tar's own end was met; the gzip is still read to its end, so damage there is an error
    private $stopped = false; // the caller has what it wants
    private $block = '';
    private $left = 0; // bytes of the current entry still to come
    private $pad = 0;
    private $sink = null;
    private $meta = null; // [type, data] while a long name or a pax header is read
    private $next = []; // what those say about the entry after them
    private $count = 0;
    private $seen = [];

    private static function reader($path)
    {
        $h = fopen($path, 'rb');
        return ['size' => filesize($path), 'read' => function ($o, $n) use ($h) { fseek($h, $o); return (string) stream_get_contents($h, $n); }, 'close' => function () use ($h) { fclose($h); }];
    }

    /** archive->read, or archive->list with $sizes, for the gzipped tar at $path. */
    public static function read($path, array $opts, $sizes = false)
    {
        $match = '/' . str_replace('/', '\/', $opts['match'] ?? '.*') . '/';
        $maxBytes = $opts['maxBytes'] ?? 104857600;
        $maxEntry = $opts['maxEntryBytes'] ?? 1073741824;
        $out = [];
        $total = 0;
        $r = self::reader($path);
        try {
            self::scan($r, function ($name, $size) use (&$out, &$total, $match, $maxBytes, $maxEntry, $sizes, $opts) {
                if (!preg_match($match, $name)) { return null; }
                if ($sizes) { $out[$name] = $size; return null; }
                if ($size > $maxEntry) { throw new \RuntimeException("tar entry $name is larger than $maxEntry bytes"); }
                $total += $size;
                if ($total > $maxBytes) { throw new \RuntimeException("tar archive expands beyond $maxBytes bytes"); }
                $data = '';
                return function ($part) use (&$out, &$data, $name, $opts) {
                    if ($part !== null) { $data .= $part; } else { $out[$name] = !empty($opts['binary']) ? base64_encode($data) : $data; }
                };
            }, ['maxEntries' => $opts['maxEntries'] ?? 5000, 'maxRatio' => $opts['maxRatio'] ?? 200]);
        } finally { ($r['close'])(); }
        return $out;
    }

    /** The archive at $path, or the one kept in it at the entry $inside, copied to a temporary file: [path, temporary?]. */
    public static function inside($path, $inside, array $opts)
    {
        if ($inside === null) { return [$path, false]; }
        if (!is_string($inside) || $inside === '') { throw new \RuntimeException('inside is the path of an archive in the archive'); }
        $r = self::reader($path);
        try { $gzip = self::isGzip($r); } finally { ($r['close'])(); }
        $maxEntry = $opts['maxEntryBytes'] ?? 1073741824;
        $ratio = $opts['maxRatio'] ?? 200;
        $tmp = tempnam(sys_get_temp_dir(), 'hxi');
        try {
            if ($gzip) {
                $found = self::read($path, ['match' => '^' . preg_quote($inside) . '$', 'binary' => true, 'maxBytes' => PHP_INT_MAX] + $opts);
                if (!isset($found[$inside])) { throw new \RuntimeException("the archive has no entry $inside"); }
                file_put_contents($tmp, base64_decode($found[$inside]));
                return [$tmp, true];
            }
            $z = new \ZipArchive();
            if ($z->open($path) !== true) { throw new \RuntimeException('not a zip archive'); }
            try {
                $max = $opts['maxEntries'] ?? 5000;
                if ($z->numFiles > $max) { throw new \RuntimeException("zip archive has {$z->numFiles} entries (limit $max)"); }
                $st = $z->statName($inside);
                if (!$st) { throw new \RuntimeException("the archive has no entry $inside"); }
                if ($st['size'] > $maxEntry) { throw new \RuntimeException("zip entry $inside expands beyond $maxEntry bytes"); }
                if ($st['size'] > 1048576 && $st['size'] > $st['comp_size'] * $ratio) { throw new \RuntimeException("zip entry $inside expands more than $ratio times; refused as a zip bomb"); }
                file_put_contents($tmp, $z->getStream($inside));
            } finally { $z->close(); }
            return [$tmp, true];
        } catch (\Throwable $e) { @unlink($tmp); throw $e; }
    }

    /** Whether a file is gzip, by its first bytes. $r is [size, read(offset, length), close()]. */
    public static function isGzip($r)
    {
        return ($r['read'])(0, 2) === "\x1f\x8b";
    }

    /**
     * Reads a gzipped tar once. $entry(name, size) is called for each regular file, in order, and answers a callable
     * to be given its bytes a part at a time and then null at its end, or null to pass it over; $stop() true ends the
     * reading early. Folders, links and devices are passed over. A leading "./" is left off a name, and a name met a
     * second time is passed over. $opts: maxEntries, maxRatio.
     */
    public static function scan($r, $entry, array $opts, $stop = null)
    {
        (new self($entry, $opts, $stop))->run($r);
    }

    private function __construct($entry, array $opts, $stop)
    {
        $this->entry = $entry;
        $this->opts = $opts;
        $this->stop = $stop;
    }

    private function run($r)
    {
        $total = 0;
        $z = inflate_init(ZLIB_ENCODING_GZIP);
        $complete = false;
        for ($at = 0; $at < $r['size'] && !$complete && !$this->stopped; $at += self::STEP) {
            $in = ($r['read'])($at, self::STEP);
            $chunk = '';
            while ($in !== '' && !$complete) {
                $before = inflate_get_read_len($z);
                $part = @inflate_add($z, $in, ZLIB_SYNC_FLUSH);
                if ($part === false) {
                    throw new \RuntimeException('the gzip archive is damaged or cut short');
                }
                $chunk .= $part;
                $rest = '';
                if (inflate_get_status($z) === ZLIB_STREAM_END) {
                    // a gzip file may be several one after another, and may be padded with empty bytes after its end
                    $rest = (string) substr($in, inflate_get_read_len($z) - $before);
                    $after = $rest === '' ? ($r['read'])($at + self::STEP, 1) : $rest[0];
                    $complete = $after === '' || $after === "\0";
                    $z = $complete ? $z : inflate_init(ZLIB_ENCODING_GZIP);
                }
                $in = $rest;
            }
            $total += strlen($chunk);
            if ($total > self::MAX_BYTES) {
                throw new \RuntimeException('tar archive expands beyond ' . self::MAX_BYTES . ' bytes');
            }
            if ($total > self::RATIO_FLOOR && $total > $r['size'] * $this->opts['maxRatio']) {
                throw new \RuntimeException("tar archive expands more than {$this->opts['maxRatio']} times; refused as a zip bomb");
            }
            $this->take($chunk);
        }
        if (!$this->stopped && !$complete) {
            throw new \RuntimeException('the gzip archive is damaged or cut short');
        }
        if (!$this->ended && !$this->stopped && ($this->left > 0 || $this->block !== '' || $this->count === 0)) {
            throw new \RuntimeException($this->count === 0 ? 'not a tar archive' : 'the tar archive ends early');
        }
    }

    private function take($chunk)
    {
        $i = 0;
        $end = strlen($chunk);
        while ($i < $end && !$this->ended && !$this->stopped) {
            if ($this->left > 0) {
                $n = min($this->left, $end - $i);
                if ($this->meta !== null) {
                    $this->meta[1] .= substr($chunk, $i, $n);
                } elseif ($this->sink) {
                    ($this->sink)($i === 0 && $n === $end ? $chunk : substr($chunk, $i, $n));
                }
                $this->left -= $n;
                $i += $n;
                if ($this->left === 0) {
                    $this->finish();
                }
            } elseif ($this->pad > 0) {
                $n = min($this->pad, $end - $i);
                $this->pad -= $n;
                $i += $n;
            } else {
                $n = min(self::BLOCK - strlen($this->block), $end - $i);
                $this->block .= substr($chunk, $i, $n);
                $i += $n;
                if (strlen($this->block) === self::BLOCK) {
                    $b = $this->block;
                    $this->block = '';
                    $this->header($b);
                }
            }
        }
    }

    private function finish()
    {
        if ($this->meta !== null) {
            list($type, $data) = $this->meta;
            if ($type === 'L') {
                $this->next['name'] = self::ascii($data, 0, strlen($data));
            } else {
                $p = self::pax($data);
                if (isset($p['path'])) {
                    $this->next['name'] = $p['path'];
                }
                if (preg_match('/^\d{1,15}$/D', $p['size'] ?? '')) {
                    $this->next['size'] = (int) $p['size'];
                }
            }
            $this->meta = null;
        } elseif ($this->sink) {
            ($this->sink)(null);
        }
        $this->sink = null;
        if ($this->stop && ($this->stop)()) {
            $this->stopped = true;
        }
    }

    private function header($b)
    {
        // the empty block that ends a tar
        if ($b === str_repeat("\0", self::BLOCK)) {
            $this->ended = true;
            return;
        }
        $stated = trim(self::ascii($b, 148, 156));
        $size = self::sizeOf($b);
        $sum = array_sum(unpack('C*', substr($b, 0, 148) . '        ' . substr($b, 156)));
        if (!preg_match('/^[0-7]+$/D', $stated) || octdec($stated) !== $sum || $size < 0) {
            throw new \RuntimeException($this->count ? 'corrupt tar archive' : 'not a tar archive');
        }
        if (++$this->count > $this->opts['maxEntries']) {
            throw new \RuntimeException("tar archive has more than {$this->opts['maxEntries']} entries");
        }
        $type = $b[156] === "\0" ? '0' : $b[156];
        $special = $type === 'L' || $type === 'x';
        if (!$special && isset($this->next['size'])) {
            $size = $this->next['size'];
        }
        $this->left = $size;
        $this->pad = (self::BLOCK - ($size % self::BLOCK)) % self::BLOCK;
        if ($special) {
            if ($size > self::MAX_META) {
                throw new \RuntimeException('corrupt tar archive');
            }
            $this->meta = [$type, ''];
        } else {
            // a POSIX header keeps the start of a long path apart; GNU's uses those bytes for something else
            $prefix = substr($b, 257, 6) === "ustar\0" ? self::ascii($b, 345, 500) : '';
            $name = $this->next['name'] ?? ($prefix === '' ? '' : "$prefix/") . self::ascii($b, 0, 100);
            $name = (string) preg_replace('#^(?:\./)+#', '', $name);
            if ($type !== 'g' && $type !== 'K') {
                $this->next = [];
            }
            if (($type === '0' || $type === '7') && $name !== '' && substr($name, -1) !== '/' && !isset($this->seen["n$name"])) {
                $this->seen["n$name"] = true;
                $this->sink = ($this->entry)($name, $size);
            }
        }
        if ($this->left === 0) {
            $this->finish();
        }
    }

    private static function ascii($b, $from, $to)
    {
        $s = substr($b, $from, $to - $from);
        $nul = strpos($s, "\0");
        return $nul === false ? $s : substr($s, 0, $nul);
    }

    /** A size field: octal text, or binary when its first bit is set (a file of 8 GB or more); -1 when it is neither. */
    private static function sizeOf($b)
    {
        if (ord($b[124]) & 0x80) {
            $n = ord($b[124]) & 0x7f;
            for ($i = 125; $i < 136; $i++) {
                $n = $n * 256 + ord($b[$i]);
                if ($n > 9007199254740991) {
                    return -1;
                }
            }
            return (int) $n;
        }
        $s = trim(self::ascii($b, 124, 136));
        return $s === '' ? 0 : (preg_match('/^[0-7]+$/D', $s) ? (int) octdec($s) : -1);
    }

    /** A pax header's records, "<length> <key>=<value>\n" each, as [key => value]. */
    private static function pax($b)
    {
        $out = [];
        $i = 0;
        while ($i < strlen($b)) {
            $sp = strpos($b, ' ', $i);
            $len = $sp !== false && preg_match('/^\d{1,9}$/D', substr($b, $i, $sp - $i)) ? (int) substr($b, $i, $sp - $i) : 0;
            if ($len <= $sp - $i || $i + $len > strlen($b)) {
                break;
            }
            $rec = (string) substr($b, $sp + 1, $len - ($sp - $i) - 2);
            $eq = strpos($rec, '=');
            if ($eq > 0) {
                $out[substr($rec, 0, $eq)] = substr($rec, $eq + 1);
            }
            $i += $len;
        }
        return $out;
    }
}
