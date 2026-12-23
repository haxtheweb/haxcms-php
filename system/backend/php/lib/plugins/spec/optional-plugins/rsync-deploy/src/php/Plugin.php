<?php
// rsync deploy (PHP). Mirrors src/nodejs/index.js. Runs exactly one command, rsync, through $ctx->exec: an argument
// list (no shell), refused unless the command is in the exec list. The SSH key reaches rsync as a private temp file
// that exec writes into {tmp} for the length of the run and removes afterwards; the key is never logged or returned.
class RsyncDeployPlugin {
  // Security (arguments): a target never starts with a dash, so rsync cannot read it as an option
  const TARGET = '/^[A-Za-z0-9_][A-Za-z0-9._-]*@[A-Za-z0-9][A-Za-z0-9.-]*:[A-Za-z0-9._~\/-]+$/D';

  public static function rsyncArgs($settings, $sitePath) {
    $port = (int) ($settings['port'] ?? 0) ?: 22;
    $ssh = "ssh -p $port -i {tmp}/id -o BatchMode=yes -o StrictHostKeyChecking=accept-new";
    $path = (string) $sitePath;
    if (substr($path, -1) !== '/') { $path .= '/'; }
    return array_merge(['-az', '--delete'], !empty($settings['dryRun']) ? ['--dry-run', '--itemize-changes'] : [], ['--exclude', '.git', '-e', $ssh, $path, $settings['target']]);
  }

  private function deploy($ctx, $reason) {
    $s = $ctx->settings;
    $key = (string) $s['privateKey'];
    if (substr($key, -1) !== "\n") { $key .= "\n"; }
    $r = $ctx->exec('rsync', self::rsyncArgs($s, $ctx->site['path']), ['files' => ['id' => ['content' => $key, 'mode' => 0600]], 'timeout' => 55000]);
    if ($r['code'] !== 0) { throw new \RuntimeException(substr((string) $r['stderr'], -500) ?: "exit {$r['code']}"); }
    $ctx->log->info("deployed to {$s['target']} ($reason)" . (!empty($s['dryRun']) ? ' [dry run]' : ''));
    return ['ran' => true, 'reason' => $reason, 'dryRun' => !empty($s['dryRun']), 'message' => !empty($s['dryRun']) ? "Dry run: nothing was copied to {$s['target']}" : "The site was copied to {$s['target']}", 'output' => substr((string) $r['stdout'], -2000)];
  }

  /**
   * Implements operation rsyncDeployScreen.
   *
   * The screen Configure opens: where the site goes, when it is sent, and a button to send it now.
   *
   * @param object $ctx
   * @return array  a screen document (schema/admin-screen.schema.json).
   */
  public function rsyncDeployScreen($ctx) {
    $s = $ctx->settings;
    $blocks = [['type' => 'stats', 'items' => [['label' => 'Destination', 'value' => $s['target']], ['label' => 'After every save', 'value' => !empty($s['deployOnCommit']) ? 'On' : 'Off']]]];
    if (!empty($s['dryRun'])) { $blocks[] = ['type' => 'notice', 'level' => 'warning', 'text' => 'Dry run is on: nothing is copied until you turn it off.']; }
    $blocks[] = ['type' => 'actions', 'items' => [['id' => 'deploy', 'label' => 'Deploy now', 'icon' => 'icons:cloud-upload', 'variant' => 'primary', 'operation' => 'rsyncDeployNow', 'confirm' => "Copy this site to {$s['target']}? Files there that are not part of this site are removed."]]];
    return ['title' => 'rsync deploy', 'description' => "Copies this site's folder to your own web server. Unpublished pages are copied too.", 'blocks' => $blocks];
  }

  /**
   * Implements operation rsyncDeployNow.
   *
   * Copies the site to the configured target with rsync right away, for an admin who does not want to wait for a
   * commit.
   *
   * @param object $ctx
   * @return array  { ran, reason, dryRun, message, output }, or a 502 response with the last line rsync wrote.
   */
  public function rsyncDeployNow($ctx) {
    try { return $this->deploy($ctx, 'manual'); }
    catch (\Throwable $e) { $ctx->log->error('rsync failed: ' . $e->getMessage()); $lines = explode("\n", trim($e->getMessage())); return ['status' => 502, 'body' => ['error' => 'rsync failed: ' . end($lines)]]; }
  }

  /**
   * Implements hook config.before.save.
   *
   * Refuses a target that is not user@host:/path and a key that is not a private key.
   *
   * @param object $ctx  subject: the settings being saved (values); previous: the stored settings.
   * @return array  the settings, or a veto.
   */
  public function configBeforeSave($ctx) {
    $v = $ctx->subject['values'] ?? [];
    if (!empty($v['target']) && !preg_match(self::TARGET, $v['target'])) { return $ctx->veto("\"{$v['target']}\" is not user@host:/path", 422); }
    if (!empty($v['privateKey']) && !preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $v['privateKey'])) { return $ctx->veto('that does not look like a private key', 422); }
    return $ctx->subject;
  }

  /**
   * Implements hook git.after.commit.
   *
   * Copies the site to the target after each commit when deployOnCommit is on. Detached: it runs after the commit
   * response is sent, and failures go to the log.
   *
   * @param object $ctx  subject: the commit (hash, message, author).
   * @return null
   */
  public function gitAfterCommit($ctx) {
    if (empty($ctx->settings['deployOnCommit'])) { return null; }
    try { $this->deploy($ctx, 'commit ' . substr((string) ($ctx->subject['hash'] ?? ''), 0, 7)); }
    catch (\Throwable $e) { $ctx->log->error('rsync after commit failed: ' . $e->getMessage()); }
    return null;
  }
}
