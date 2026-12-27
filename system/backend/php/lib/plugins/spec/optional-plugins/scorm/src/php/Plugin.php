<?php
// SCORM courses (PHP). Mirrors src/nodejs/index.js; both write identical files.
// A package is unpacked as it is, in the plugin's package folder, plus two files: hax-scorm.json, what the player needs to
// know, and hax-scorm-api.js, the SCORM API, which every page of the course loads first. Core serves it all in an
// origin of its own (unpacksPackages in plugin.yaml), so nothing here has to trust what a package holds.
class ScormPlugin {
  const FOLDER = 'files/haxcms-managed/packages/scorm';
  const API = 'hax-scorm-api.js';
  const INFO = 'hax-scorm.json';

  private static function bad($status, $error) { return ['status' => $status, 'body' => ['error' => $error]]; }

  // ---- imsmanifest.xml ----
  /** Text of the manifest: the references XML has, decoded; white space as one space; at most 200 characters. */
  private static function text($s) {
    $s = preg_replace('/<!\[CDATA\[([\s\S]*?)\]\]>/', '$1', (string) $s);
    $s = preg_replace_callback('/&(#[0-9]{1,7}|#x[0-9a-fA-F]{1,6}|lt|gt|quot|apos|amp);/', function ($m) {
      $named = ['lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'", 'amp' => '&'];
      if (isset($named[$m[1]])) { return $named[$m[1]]; }
      $code = $m[1][1] === 'x' ? hexdec(substr($m[1], 2)) : (int) substr($m[1], 1);
      return $code > 31 && $code <= 0x10FFFF && !($code >= 0xD800 && $code <= 0xDFFF) ? mb_chr($code, 'UTF-8') : ' ';
    }, $s);
    return mb_substr(preg_replace('/^ | $/D', '', preg_replace('/[ \t\r\n]+/', ' ', $s)), 0, 200, 'UTF-8');
  }

  /** The manifest without its comments; one that never ends takes the rest with it. */
  private static function uncommented($xml) {
    $parts = explode('<!--', (string) $xml);
    foreach ($parts as $i => $part) {
      if ($i > 0) { $end = strpos($part, '-->'); $parts[$i] = $end === false ? '' : substr($part, $end + 3); }
    }
    return implode('', $parts);
  }

  /** The attributes of a tag by lower-case name without its prefix: adlcp:scormType is scormtype. */
  private static function attributes($s) {
    $out = [];
    preg_match_all('/([A-Za-z_][\w.-]*:)?([A-Za-z_][\w.-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', (string) $s, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
    foreach ($all as $m) {
      if ($m[1] !== 'xmlns:') { $out[strtolower($m[2])] = self::text($m[3] ?? $m[4]); }
    }
    return $out;
  }

  /** Every opening tag of one name, any prefix, in order: [[at, end, attrs]]. */
  private static function tags($xml, $name) {
    preg_match_all('/<(?:[A-Za-z_][\w.-]*:)?' . $name . '(?=[\s\/>])([^<>]*)>/i', $xml, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    return array_map(function ($m) { return ['at' => $m[0][1], 'end' => $m[0][1] + strlen($m[0][0]), 'attrs' => self::attributes($m[1][0])]; }, $all);
  }

  /** The text of the first element of one name, '' when there is none. */
  private static function first($xml, $name) {
    return preg_match('/<(?:[A-Za-z_][\w.-]*:)?' . $name . '(?:\s[^<>]*)?>\s*(<!\[CDATA\[[\s\S]*?\]\]>|[^<]*)/i', $xml, $m) ? self::text($m[1]) : '';
  }

  /** A path in the package: its parts joined, with %20 and the like as what they stand for; null when it leaves it. */
  private static function join(...$parts) {
    $p = implode('', $parts);
    $plain = rawurldecode($p);
    if (!preg_match('/%(?![0-9a-fA-F]{2})/', $p) && mb_check_encoding($plain, 'UTF-8')) { $p = $plain; }
    $out = [];
    foreach (explode('/', $p) as $x) {
      if ($x === '..') {
        if (count($out) === 0) { return null; }
        array_pop($out);
      } elseif ($x !== '' && $x !== '.') { $out[] = $x; }
    }
    return implode('/', $out);
  }

  /**
   * What a manifest says: { title, version, launch, query, mastery, launchData }, or { error } for one this plugin
   * cannot play. One lesson only: the parts of a course with several are chosen by rules a platform has to run.
   */
  public static function readManifest($source) {
    $xml = self::uncommented($source);
    if (count(self::tags($xml, 'manifest')) === 0) { return ['error' => 'This zip has no readable imsmanifest.xml, so it is not a SCORM package']; }
    if (preg_match('/common cartridge/i', self::first($xml, 'schema'))) { return ['error' => 'This is a course export (Common Cartridge), not a SCORM package. Import it as a new site from the workbench.']; }
    $said = self::first($xml, 'schemaversion');
    $version = preg_match('/^\s*1\.[012]/', $said) || ($said === '' && strpos($xml, 'adlcp_rootv1p2') !== false) ? '1.2' : '2004';

    $base = (self::tags($xml, 'manifest')[0]['attrs']['base'] ?? '') . (self::tags($xml, 'resources')[0]['attrs']['base'] ?? '');
    $resources = [];
    foreach (self::tags($xml, 'resource') as $r) {
      if (($r['attrs']['identifier'] ?? '') !== '' && ($r['attrs']['href'] ?? '') !== '') { $resources[$r['attrs']['identifier']] = $r['attrs']; }
    }

    $orgs = self::tags($xml, 'organization');
    $chosen = self::tags($xml, 'organizations')[0]['attrs']['default'] ?? null;
    $org = $orgs[0] ?? null;
    foreach ($orgs as $o) {
      if ($chosen !== null && ($o['attrs']['identifier'] ?? null) === $chosen) { $org = $o; break; }
    }
    $outline = $org ? substr($xml, $org['end']) : '';
    if ($org && preg_match('/<\/(?:[A-Za-z_][\w.-]*:)?organization\s*>/i', $outline, $m, PREG_OFFSET_CAPTURE)) { $outline = substr($outline, 0, $m[0][1]); }
    $items = self::tags($outline, 'item');
    $lessons = [];
    foreach ($items as $i => $item) {
      $own = isset($items[$i + 1]) ? substr($outline, $item['end'], $items[$i + 1]['at'] - $item['end']) : substr($outline, $item['end']);
      if (isset($resources[$item['attrs']['identifierref'] ?? ''])) { $lessons[] = ['item' => $item['attrs'], 'own' => $own]; }
    }
    $different = count(array_unique(array_map(function ($x) { return $x['item']['identifierref']; }, $lessons)));
    if ($different > 1) { return ['error' => "This package has $different lessons. Only packages with one lesson can be added: export each lesson on its own."]; }

    $lesson = $lessons[0] ?? ['item' => [], 'own' => ''];
    $resource = $resources[$lesson['item']['identifierref'] ?? ''] ?? null;
    foreach ($resources as $r) {
      if ($resource === null && ($r['scormtype'] ?? '') === 'sco') { $resource = $r; }
    }
    $resource = $resource ?? (array_values($resources)[0] ?? null);
    if (!$resource) { return ['error' => 'The package names no page to start with, so there is nothing to play']; }
    if (preg_match('/^(?:[a-z][a-z0-9+.-]*:|\/\/)/i', $resource['href'])) { return ['error' => 'The package starts on another website, so it cannot be kept on this one']; }

    preg_match('/^([^?#]*)(.*)$/s', $resource['href'], $m);
    $launch = self::join($base, $resource['base'] ?? '', $m[1]);
    if ($launch === null || $launch === '') { return ['error' => "The package's first page is outside the package"]; }
    // an item's parameters follow the address, as both versions put it: "?a=b", "#x" or "a=b"
    $query = $m[2];
    $more = $lesson['item']['parameters'] ?? '';
    if (substr($more, 0, 1) === '#') { $query .= strpos($query, '#') !== false ? '' : $more; }
    elseif (ltrim($more, '?&') !== '') { $query .= (strpos($query, '?') !== false ? '&' : '?') . ltrim($more, '?&'); }
    $passing = self::first($lesson['own'], $version === '1.2' ? 'masteryscore' : 'minNormalizedMeasure');
    $title = self::first($lesson['own'], 'title');
    if ($title === '') { $title = self::first($outline, 'title'); }
    return [
      'title' => $title !== '' ? $title : 'Course',
      'version' => $version,
      'launch' => $launch,
      'query' => $query,
      'mastery' => preg_match('/^-?\d+(\.\d+)?$/D', $passing) ? $passing : '',
      'launchData' => self::first($lesson['own'], 'dataFromLMS'),
    ];
  }

  /** A page with the API as the first script it runs. Bytes in, bytes out: the page's own encoding is not touched. */
  private static function withApi($page, $src, $whole) {
    $script = '<script src="' . $src . '"></script>';
    foreach (['/<head(?:\s[^<>]*)?>/i', '/<html(?:\s[^<>]*)?>/i'] as $re) {
      if (preg_match($re, $page, $m, PREG_OFFSET_CAPTURE)) {
        $at = $m[0][1] + strlen($m[0][0]);
        return substr($page, 0, $at) . $script . substr($page, $at);
      }
    }
    if (!$whole) { return null; } // a piece of markup the course loads itself
    return preg_match('/^\s*<!doctype[^<>]*>/i', $page, $m) ? $m[0] . $script . substr($page, strlen($m[0])) : $script . $page;
  }

  private static function json($v) { return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS); }

  /**
   * Implements operation scormList.
   *
   * The packages on this site, for the editor's "Add SCORM course" program.
   *
   * @param object $ctx
   * @return array  { items }, newest first.
   */
  public function scormList($ctx) {
    $items = $ctx->storage->read('packages') ?: [];
    usort($items, function ($a, $b) { return strcmp($b['added'], $a['added']); });
    return ['items' => $items];
  }

  /**
   * Implements operation scormAdd.
   *
   * Reads the manifest of an uploaded zip, unpacks it into a folder of its own and gives its pages the SCORM API. One
   * transaction: when anything fails, nothing of the package stays.
   *
   * @param object $ctx
   * @param array $req  $req['body']['file']: the zip, as files/<path>.
   * @return array  the package with its warnings, or a 422 response that says what is wrong.
   */
  public function scormAdd($ctx, $req) {
    $source = $req['body']['file'] ?? '';
    $source = ltrim(is_string($source) ? $source : '', '/');
    if (!preg_match('/^files\/.+\.zip$/iD', $source)) { return self::bad(422, 'Choose a .zip file'); }
    $zip = ['file' => $source];
    try {
      $entries = array_map('strval', array_keys((array) $ctx->archive->list($zip)));
    } catch (\Throwable $e) {
      return self::bad(422, 'That file could not be opened as a zip');
    }
    // the manifest is at the top, or one folder down when a folder was zipped instead of what is in it
    $found = array_values(array_filter($entries, function ($e) { return (bool) preg_match('/^(?:[^\/]+\/)?imsmanifest\.xml$/iD', $e); }));
    usort($found, function ($a, $b) { return strlen($a) - strlen($b) ?: strcmp($a, $b); });
    if (count($found) === 0) { return self::bad(422, 'This zip has no imsmanifest.xml, so it is not a SCORM package'); }
    $manifest = $found[0];
    $read = (array) $ctx->archive->read($zip, ['match' => '^' . preg_replace('/[^A-Za-z0-9\/]/', '\\\\$0', $manifest) . '$']);
    $xml = (string) reset($read);
    $about = self::readManifest($xml);
    if (isset($about['error'])) { return self::bad(422, $about['error']); }
    $slash = strrpos($manifest, '/');
    $launch = ($slash === false ? '' : substr($manifest, 0, $slash + 1)) . $about['launch'];
    if (!in_array($launch, $entries, true)) { return self::bad(422, "The package's first page, {$about['launch']}, is not in the zip"); }

    $hash = substr(hash('sha256', $xml), 0, 12);
    $id = substr(hash('sha256', "$source|" . $ctx->now() . "|$hash"), 0, 12);
    $to = self::FOLDER . "/$id";
    try {
      $written = $ctx->archive->extract($zip, ['to' => $to]);
      $pages = (array) $ctx->archive->read($zip, ['match' => '\.[hH][tT][mM][lL]?$', 'binary' => true]);
    } catch (\Throwable $e) {
      $ctx->log->warn("$source could not be unpacked", ['reason' => $e->getMessage()]);
      return $ctx->veto('This package is too large or damaged and could not be unpacked', 422);
    }
    $sizes = (array) $written['files'];
    if (!isset($sizes["$to/$launch"])) { return $ctx->veto("The package's first page, {$about['launch']}, has a name this site cannot keep. Use letters, digits, dots, dashes and underscores.", 422); }

    $warnings = [];
    foreach ($pages as $entry => $data) {
      $entry = (string) $entry;
      if (!isset($sizes["$to/$entry"])) { continue; }
      $page = base64_decode($data);
      $starts = $entry === $launch;
      if (in_array(substr($page, 0, 2), ["\xFF\xFE", "\xFE\xFF"], true)) {
        if ($starts) { return $ctx->veto("The package's first page is saved as UTF-16. Save it as UTF-8 and add the package again.", 422); }
        continue;
      }
      if ($starts && preg_match('/<i?frame[\s>]/i', $page)) { $warnings[] = 'This course shows its pages in frames. Courses run apart from your site to keep it safe, and one that reaches between its frames may not play. Try it before you share it.'; }
      $out = self::withApi($page, str_repeat('../', substr_count($entry, '/')) . self::API, $starts);
      if ($out !== null) { $ctx->files->put("$to/$entry", base64_encode($out)); }
    }
    $left = array_values(array_filter(array_map(function ($s) { return $s['entry']; }, $written['skipped'] ?? []), function ($e) { return !preg_match('/(^|\/)(\.|__MACOSX\/)/', $e); }));
    $n = count($left);
    if ($n > 0) { $warnings[] = "$n " . ($n === 1 ? 'file was' : 'files were') . ' left out because of ' . ($n === 1 ? 'its name' : 'their names') . ': ' . implode(', ', array_slice($left, 0, 5)) . ($n > 5 ? ' and more' : '') . '. Use letters, digits, dots, dashes and underscores.'; }

    $ctx->files->put("$to/" . self::API, base64_encode($ctx->package->read('data/' . self::API)));
    $info = ['id' => $id, 'title' => $about['title'], 'version' => $about['version'], 'launch' => $launch, 'query' => $about['query'], 'hash' => $hash, 'mastery' => $about['mastery'], 'launchData' => $about['launchData']];
    $ctx->files->put("$to/" . self::INFO, base64_encode(self::json($info)));

    $files = array_map('strval', array_keys($sizes));
    array_push($files, "$to/" . self::API, "$to/" . self::INFO);
    sort($files, SORT_STRING);
    $now = (int) $ctx->now();
    $item = ['id' => $id, 'title' => $about['title'], 'version' => $about['version'], 'launch' => $launch, 'files' => count($files), 'bytes' => array_sum($sizes), 'added' => gmdate('Y-m-d\TH:i:s', intdiv($now, 1000)) . sprintf('.%03dZ', $now % 1000), 'source' => substr($source, strlen('files/'))];
    $ctx->storage->update('packages', function ($list) use ($item) { return array_merge($list ?: [], [$item]); });
    $ctx->storage->update('contents', function ($all) use ($id, $files) { return (array) ($all ?: []) + [$id => $files]; });
    return $item + ['warnings' => $warnings];
  }

  /**
   * Implements operation scormRemove.
   *
   * Removes packages and every file unpacked for them. A page that still shows one says it is not there.
   *
   * @param object $ctx
   * @param array $req  $req['body']['ids']: the packages to remove.
   * @return array  { removed, message }
   */
  public function scormRemove($ctx, $req) {
    $ids = $req['body']['ids'] ?? null;
    $ids = is_array($ids) ? array_map('strval', array_filter($ids, 'is_scalar')) : [];
    $gone = [];
    foreach ($ctx->storage->read('packages') ?: [] as $p) {
      if (in_array($p['id'], $ids, true)) { $gone[] = $p['id']; }
    }
    $contents = (array) ($ctx->storage->read('contents') ?: []);
    foreach ($gone as $id) {
      foreach ($contents[$id] ?? [] as $file) {
        if (strpos($file, self::FOLDER . "/$id/") === 0) { $ctx->files->remove($file); }
      }
    }
    $ctx->storage->update('packages', function ($list) use ($gone) {
      return array_values(array_filter($list ?: [], function ($p) use ($gone) { return !in_array($p['id'], $gone, true); }));
    });
    $ctx->storage->update('contents', function ($all) use ($gone) { return (object) array_diff_key((array) ($all ?: []), array_flip($gone)); });
    $n = count($gone);
    return ['removed' => $n, 'message' => "Removed $n " . ($n === 1 ? 'course' : 'courses')];
  }

  /**
   * Implements operation scormScreen.
   *
   * The screen Configure opens: every package, its size and when it was added, to remove the ones not used.
   *
   * @param object $ctx
   * @return array  a screen document (schema/admin-screen.schema.json).
   */
  public function scormScreen($ctx) {
    return [
      'title' => 'Courses on this site',
      'description' => 'To add one, open Merlin while editing a page and choose Add SCORM course.',
      'blocks' => [
        [
          'type' => 'table',
          'caption' => 'SCORM courses',
          'columns' => [['key' => 'title', 'label' => 'Course'], ['key' => 'version', 'label' => 'SCORM'], ['key' => 'size', 'label' => 'Size'], ['key' => 'added', 'label' => 'Added', 'kind' => 'time'], ['key' => 'source', 'label' => 'File']],
          'rows' => array_map(function ($p) {
            return ['id' => $p['id'], 'title' => $p['title'], 'version' => $p['version'], 'size' => number_format(max(1, round($p['bytes'] / 104857.6)) / 10, 1, '.', '') . ' MB', 'added' => $p['added'], 'source' => $p['source']];
          }, $this->scormList($ctx)['items']),
          'rowKey' => 'id',
          'select' => true,
          'empty' => 'No courses yet.',
        ],
        ['type' => 'actions', 'items' => [['id' => 'remove', 'label' => 'Remove', 'icon' => 'icons:delete', 'variant' => 'danger', 'operation' => 'scormRemove', 'selection' => 'required', 'confirm' => 'Remove the checked courses? Pages that show them will say the course is not available.']]],
      ],
    ];
  }
}
