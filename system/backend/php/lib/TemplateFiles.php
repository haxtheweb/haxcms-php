<?php
/**
 * Templates carry the files they use (haxtheweb/issues#3499): copies of the
 * site files a template's HTML names, kept beside it, so inserting it into
 * another site brings them along. Spec:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#templates-carry-the-files-they-use
 * Kept identical in haxcms-nodejs (src/lib/templateFiles.js).
 *
 * Invariants:
 * - a name is read only when every segment is a plain name (no "..", no
 *   empty segment, no backslash, not absolute) and it resolves, links
 *   followed, to a regular file inside the site's files/ folder; a link is
 *   never read;
 * - a template carries at most MAX_FILES files and MAX_BYTES together; when
 *   refused nothing is copied and what it carried stays;
 * - carried files are copied into a fresh folder and swapped in inside the
 *   scope's write lock, together with metadata.files;
 * - using a template never overwrites a site file: a different file already
 *   there makes the copy go to the first free <name>-<n>.<ext>, and only
 *   references to files that moved are rewritten.
 */
include_once dirname(__FILE__) . '/JosIndexStorage.php';
include_once dirname(__FILE__) . '/StorageResolver.php';

class TemplateFilesException extends Exception
{
    public $errorCode;
    public $status;

    public function __construct($errorCode, $message, $status = 400)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->status = $status;
    }
}

class TemplateFiles
{
    const MAX_FILES = 50;
    const MAX_BYTES = 26214400;
    const FREE_NAME_TRIES = 1000;

    // a files/ path's part under files/, decoded, or null when it isn't a
    // plain relative name
    public static function relativeName($token)
    {
        $value = preg_replace('/^\.\//', '', (string) $token);
        if (strpos($value, 'files/') !== 0) {
            return null;
        }
        $value = substr($value, strlen('files/'));
        $value = preg_split('/[?#]/', $value)[0];
        $decoded = rawurldecode($value);
        if ($decoded === '' || strpos($decoded, '\\') !== false || strpos($decoded, "\0") !== false) {
            return null;
        }
        $segments = explode('/', $decoded);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }
        return implode('/', $segments);
    }

    /**
     * The files/ names a template's HTML uses, in the order it names them:
     * each attribute value, whole or one srcset candidate.
     *
     * @return array list of array('token' => as written, 'rel' => name under files/)
     */
    public static function referencedFiles($content)
    {
        $found = array();
        $seen = array();
        $html = is_string($content) ? $content : '';
        // a quoted attribute value; the stored HTML is serialized, so values
        // are always quoted
        preg_match_all('/=\s*(?:"([^"]*)"|\'([^\']*)\')/', $html, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $value = isset($match[2]) && $match[1] === '' ? $match[2] : $match[1];
            $candidates = strpos($value, ',') !== false
                ? array_map(function ($part) {
                    $words = preg_split('/\s+/', trim($part));
                    return $words[0];
                }, explode(',', $value))
                : array(trim($value));
            foreach ($candidates as $candidate) {
                $token = preg_split('/[?#]/', $candidate)[0];
                $rel = self::relativeName($token);
                if ($rel !== null && !isset($seen[$rel])) {
                    $seen[$rel] = true;
                    $found[] = array('token' => $token, 'rel' => $rel);
                }
            }
        }
        return $found;
    }

    // the file a name points to inside a folder, or null: a regular file
    // whose real path stays inside the folder, never a link
    private static function fileInside($root, $rel)
    {
        $realRoot = realpath($root);
        if ($realRoot === false) {
            return null;
        }
        $candidate = $realRoot . '/' . $rel;
        if (is_link($candidate) || !is_file($candidate)) {
            return null;
        }
        $real = realpath($candidate);
        if ($real === false || strpos($real, $realRoot . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        return array('file' => $real, 'size' => filesize($real));
    }

    private static function sameBytes($a, $b)
    {
        return filesize($a) === filesize($b) && hash_file('sha256', $a) === hash_file('sha256', $b);
    }

    // name-2.ext, name-3.ext ... for the nth try
    private static function withSuffix($name, $n)
    {
        $slash = strrpos($name, '/');
        $slash = $slash === false ? -1 : $slash;
        $dot = strrpos($name, '.');
        return $dot !== false && $dot > $slash + 1
            ? substr($name, 0, $dot) . '-' . $n . substr($name, $dot)
            : $name . '-' . $n;
    }

    private static function siteFilesRoot($site)
    {
        return StorageResolver::siteDirectoryOf($site) . '/files';
    }

    private static function copyInto($from, $target)
    {
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create ' . basename($directory));
        }
        if (!@copy($from, $target)) {
            throw new RuntimeException('Unable to copy ' . basename($from));
        }
    }

    /**
     * Copy the site files a template uses into its files folder and record
     * them (carryTemplateFiles).
     *
     * @return array metadata.files
     */
    public static function carry($site, JosIndexStorage $storage, $scope, $id)
    {
        $record = $storage->get($id, array('scope' => $scope));
        if ($record === null) {
            throw new TemplateFilesException('not-found', 'template not found', 404);
        }
        $root = self::siteFilesRoot($site);
        $picked = array();
        $total = 0;
        foreach (self::referencedFiles($record['content']) as $reference) {
            $found = self::fileInside($root, $reference['rel']);
            if ($found === null) {
                continue;
            }
            $picked[] = array('rel' => $reference['rel'], 'file' => $found['file'], 'size' => $found['size']);
            $total += $found['size'];
        }
        if (count($picked) > self::MAX_FILES) {
            throw new TemplateFilesException('too-many-files', 'a template carries at most ' . self::MAX_FILES . ' files');
        }
        if ($total > self::MAX_BYTES) {
            throw new TemplateFilesException('files-too-large', 'a template carries at most ' . self::MAX_BYTES . ' bytes of files', 413);
        }
        $folder = $storage->filesPath($scope, $id);
        $files = $storage->setCarriedFiles($scope, $id, function () use ($folder, $picked) {
            $fresh = $folder . '.' . bin2hex(random_bytes(8)) . '.tmp';
            try {
                foreach ($picked as $item) {
                    self::copyInto($item['file'], $fresh . '/' . $item['rel']);
                }
                JosIndexStorage::removeTree($folder);
                if (count($picked) > 0 && !@rename($fresh, $folder)) {
                    throw new RuntimeException('Unable to keep the template files');
                }
            } finally {
                JosIndexStorage::removeTree($fresh);
            }
            return array_map(function ($item) {
                return array('path' => 'files/' . $item['rel'], 'size' => $item['size']);
            }, $picked);
        });
        if ($files === null) {
            throw new TemplateFilesException('not-found', 'template not found', 404);
        }
        return $files;
    }

    /**
     * A template's content for this site, with the files it carries put into
     * the site's files/ folder (useTemplate).
     *
     * @return array array('content' => string, 'files' => list)
     */
    public static function useIn($site, JosIndexStorage $storage, $scope, $id)
    {
        $record = $storage->get($id, array('scope' => $scope));
        if ($record === null) {
            throw new TemplateFilesException('not-found', 'template not found', 404);
        }
        $content = is_string($record['content']) ? $record['content'] : '';
        $metadata = $record['metadata'];
        if ($metadata instanceof stdClass) {
            $metadata = get_object_vars($metadata);
        }
        $listed = is_array($metadata) && isset($metadata['files']) && is_array($metadata['files']) ? $metadata['files'] : array();
        if (count($listed) === 0) {
            return array('content' => $content, 'files' => array());
        }
        $folder = $storage->filesPath($scope, $id);
        $root = self::siteFilesRoot($site);
        $tokens = array();
        foreach (self::referencedFiles($content) as $reference) {
            $tokens[$reference['rel']][] = $reference['token'];
        }
        $moved = array();
        foreach ($listed as $item) {
            $item = $item instanceof stdClass ? get_object_vars($item) : $item;
            $rel = self::relativeName(is_array($item) && isset($item['path']) ? (string) $item['path'] : '');
            $carried = $rel === null ? null : self::fileInside($folder, $rel);
            if ($carried === null) {
                continue;
            }
            $to = $rel;
            $suffix = 1;
            $copied = false;
            for ($n = 1; $n <= self::FREE_NAME_TRIES; $n++) {
                $suffix = $n;
                $to = $n === 1 ? $rel : self::withSuffix($rel, $n);
                $target = $root . '/' . $to;
                if (!file_exists($target) && !is_link($target)) {
                    self::copyInto($carried['file'], $target);
                    $copied = true;
                    break;
                }
                $existing = self::fileInside($root, $to);
                if ($existing !== null && self::sameBytes($existing['file'], $carried['file'])) {
                    break;
                }
                if ($n === self::FREE_NAME_TRIES) {
                    throw new TemplateFilesException('no-free-name', 'no free name for files/' . $rel, 409);
                }
            }
            $moved[] = array('from' => 'files/' . $rel, 'to' => 'files/' . $to, 'copied' => $copied);
            if ($to !== $rel && isset($tokens[$rel])) {
                foreach ($tokens[$rel] as $token) {
                    $next = self::withSuffix($token, $suffix);
                    $content = preg_replace_callback(
                        '/(^|["\'\s,=])' . preg_quote($token, '/') . '(?=["\'\s,?#]|$)/',
                        function ($match) use ($next) {
                            return $match[1] . $next;
                        },
                        $content
                    );
                }
            }
        }
        return array('content' => $content, 'files' => $moved);
    }
}
