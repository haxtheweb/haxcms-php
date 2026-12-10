<?php
// Glossary (PHP). Mirrors src/nodejs/index.js. Terms render as core's vocab-term element, so the plugin ships no element.
class GlossaryPlugin {
  private static function esc($s) { return strtr((string) $s, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;']); }
  private static function norm($t) { return mb_strtolower(trim((string) $t), 'UTF-8'); }

  /**
   * Implements operation glossaryList.
   *
   * Lists the glossary terms in alphabetical order.
   *
   * @param object $ctx
   * @return array  glossaryTerm records.
   */
  public function glossaryList($ctx) {
    $all = $ctx->entities->list('glossaryTerm');
    usort($all, function ($a, $b) { return strcmp(self::norm($a['term'] ?? ''), self::norm($b['term'] ?? '')); });
    return $all;
  }

  /**
   * Implements operation glossaryCreate.
   *
   * Adds a term with its definition and aliases; the entity hooks refuse duplicates and terms without a definition.
   *
   * @param object $ctx
   * @param array $req  body: term, definition, aliases.
   * @return array  the stored term, or a 409/422 response.
   */
  public function glossaryCreate($ctx, $req) {
    $b = $req['body'] ?? [];
    $term = trim((string) ($b['term'] ?? ''));
    $r = $ctx->entities->save('glossaryTerm', [
      'uuid' => 'term-' . preg_replace('/[^a-z0-9]+/', '-', self::norm($b['term'] ?? '')),
      'term' => $term,
      'definition' => trim((string) ($b['definition'] ?? '')),
      'aliases' => array_map('strval', $b['aliases'] ?? []),
    ]);
    if (!empty($r['veto'])) { return ['status' => $r['veto']['status'] ?? 409, 'body' => ['error' => $r['veto']['message']]]; }
    return $r['record'];
  }

  /**
   * Implements hook entity.before.create.
   *
   * Refuses a new glossary term without a definition, or whose name or aliases are already in the glossary. The
   * entity hooks guard the glossary for every writer (this plugin's route, an import, another plugin).
   *
   * @param object $ctx  subject: the glossaryTerm record being created.
   * @return array  the term, or a veto.
   */
  public function entityBeforeCreate($ctx) {
    $t = $ctx->subject;
    if (empty($t['term']) || empty($t['definition'])) { return $ctx->veto('a term needs a definition', 422); }
    $names = [];
    foreach ($ctx->entities->list('glossaryTerm') as $x) {
      foreach (array_merge([$x['term'] ?? ''], $x['aliases'] ?? []) as $n) { $names[self::norm($n)] = true; }
    }
    foreach (array_merge([$t['term']], $t['aliases'] ?? []) as $n) {
      $n = self::norm($n);
      if (isset($names[$n])) { return $ctx->veto("\"$n\" is already in the glossary", 409); }
    }
    return $t;
  }

  /**
   * Implements hook entity.before.update.
   *
   * Refuses a glossary term update that leaves out the term or its definition, for every writer.
   *
   * @param object $ctx  subject: the glossaryTerm record as updated; previous: the stored record.
   * @return array  the term, or a veto.
   */
  public function entityBeforeUpdate($ctx) {
    return (!empty($ctx->subject['term']) && !empty($ctx->subject['definition'])) ? $ctx->subject : $ctx->veto('a term needs a definition', 422);
  }

  /**
   * Implements hook render.after.content.
   *
   * Wraps the first appearance of each term in the page text in core's <vocab-term> with its definition, never
   * inside tags, links, headings or code.
   *
   * @param object $ctx  subject: the render state (page, content).
   * @return array|null  the render state with terms marked, or null when the glossary is empty.
   */
  public function renderAfterContent($ctx) {
    $terms = [];
    foreach ($ctx->entities->list('glossaryTerm') as $t) {
      foreach (array_merge([$t['term'] ?? ''], $t['aliases'] ?? []) as $name) { $terms[] = ['name' => (string) $name, 'def' => (string) ($t['definition'] ?? '')]; }
    }
    if (!$terms) { return null; }
    usort($terms, function ($a, $b) { return mb_strlen($b['name'], 'UTF-8') - mb_strlen($a['name'], 'UTF-8'); });
    $seen = [];
    // A tag's attributes may hold < and > inside quotes (HTML serializers, haxcms-php's storage among them, only escape & and
    // " in attribute values), so a tag is matched by skipping quoted strings, not by stopping at the first >.
    $parts = preg_split('/(<(?:[^>"\']|"[^"]*"|\'[^\']*\')+>)/', (string) $ctx->subject['content'], -1, PREG_SPLIT_DELIM_CAPTURE);
    $skip = 0;
    foreach ($parts as $i => $p) {
      if (strncmp($p, '<', 1) === 0) {
        if (preg_match('/^<(a|h[1-6]|code|pre|vocab-term)\b/i', $p)) { $skip++; }
        elseif (preg_match('/^<\/(a|h[1-6]|code|pre|vocab-term)>/i', $p)) { $skip = max(0, $skip - 1); }
        continue;
      }
      if ($skip) { continue; }
      // pieces of this text node; a matched term becomes an array, so a later term never matches inside one
      $pieces = [$p];
      foreach ($terms as $t) {
        if (isset($seen[self::norm($t['def'])])) { continue; }
        $re = '/\b' . preg_quote($t['name'], '/') . '\b/iu';
        foreach ($pieces as $j => $piece) {
          if (!is_string($piece)) { continue; }
          if (!preg_match($re, $piece, $m, PREG_OFFSET_CAPTURE)) { continue; }
          $seen[self::norm($t['def'])] = true;
          $at = $m[0][1];
          array_splice($pieces, $j, 1, [substr($piece, 0, $at), ['word' => $m[0][0], 'def' => $t['def']], substr($piece, $at + strlen($m[0][0]))]);
          break;
        }
      }
      // the matched words are page text (already HTML), so only a quote needs escaping to sit in the term attribute
      $parts[$i] = implode('', array_map(function ($x) {
        return is_string($x) ? $x : '<vocab-term term="' . str_replace('"', '&quot;', $x['word']) . '" information="' . self::esc($x['def']) . '" popover-mode>' . $x['word'] . '</vocab-term>';
      }, $pieces));
    }
    $out = $ctx->subject;
    $out['content'] = implode('', $parts);
    return $out;
  }
}
