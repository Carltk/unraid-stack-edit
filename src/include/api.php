<?php
/* Stack Edit API. POST only; Unraid's prepend checks csrf_token before this runs.
 *
 * Trust model. A stack is found from Docker's compose labels, so every stack counts, registered
 * with Compose Manager or not. Labels can be set by anyone who can start a container, and an image
 * can carry them, so they are checked before use: the project name must be a valid compose name,
 * containers from images that carry compose labels themselves are ignored, every container of a
 * project must agree on where it lives, and every file must resolve (symlinks followed) inside
 * /mnt or Compose Manager's projects folder. The browser names a project and a path; the path is
 * honoured only if it is one of the files that project uses.
 *
 * Commands run as argument lists through proc_open, with no shell, except Apply, which starts a
 * detached `sh -c` whose every word is passed through escapeshellarg.
 */
header('Content-Type: application/json');

const BACKUPS = '/boot/config/plugins/stack.edit/backups';
const WORK = '/tmp/stack.edit';
const KEEP_BACKUPS = 20;
const MAX_BYTES = 1048576;
const READONLY_MARKER = '.stack-edit-readonly';
const NAME_RE = '/^[a-z0-9][a-z0-9_-]*$/';
const CM_PROJECTS = '/boot/config/plugins/compose.manager/projects';
const ALLOWED_ROOTS = ['/mnt/', CM_PROJECTS . '/'];

function out(array $a, int $code = 200): void {
  http_response_code($code);
  echo json_encode($a, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}
function fail(string $msg, int $code = 400, array $extra = []): void { out(['ok' => false, 'error' => $msg] + $extra, $code); }

/** Run argv without a shell. stderr goes to a temp file so a chatty child cannot block. */
function run(array $argv, ?array $env = null): array {
  $err = tmpfile();
  $p = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $err], $pipes, null, $env);
  if (!is_resource($p)) { fclose($err); return [127, '', "cannot run {$argv[0]}"]; }
  $o = stream_get_contents($pipes[1]);
  fclose($pipes[1]);
  $c = proc_close($p);
  rewind($err);
  $e = stream_get_contents($err);
  fclose($err);
  return [$c, $o, $e];
}

function absPath(string $base, string $p): string {
  return $p !== '' && $p[0] === '/' ? $p : rtrim($base, '/') . '/' . $p;
}

/** Collapse . and .. without touching the disk (the file may not exist yet). */
function normPath(string $p): string {
  $parts = [];
  foreach (explode('/', $p) as $s) {
    if ($s === '' || $s === '.') continue;
    if ($s === '..') { array_pop($parts); continue; }
    $parts[] = $s;
  }
  return '/' . implode('/', $parts);
}

function under(string $path, string $dir): bool {
  $dir = rtrim($dir, '/');
  return $path === $dir || strpos($path, $dir . '/') === 0;
}

/** Compose Manager's custom env file for a stack folder, if it set one (it passes it with -e). */
function cmEnvPath(string $workdir): ?string {
  foreach (glob(CM_PROJECTS . '/*', GLOB_ONLYDIR) ?: [] as $d) {
    $target = is_file("$d/indirect") ? trim((string)file_get_contents("$d/indirect")) : $d;
    if ($target === '' || normPath($target) !== $workdir || !is_file("$d/envpath")) continue;
    $e = trim((string)file_get_contents("$d/envpath"));
    return $e !== '' && $e[0] === '/' ? normPath($e) : null;
  }
  return null;
}

/** Every compose project on this host: name => {workdir, composeFiles, envFile, containers, conflict}. */
function projects(): array {
  [$c, $ids] = run(['docker', 'ps', '-aq', '--no-trunc']);
  $ids = array_values(array_filter(explode("\n", trim($ids))));
  if ($c !== 0 || !$ids) return [];
  [, $js] = run(array_merge(['docker', 'inspect', '--format', '{{json .}}'], $ids));
  $rows = [];
  $images = [];
  foreach (explode("\n", trim($js)) as $line) {
    if (!($j = json_decode($line, true))) continue;
    $rows[] = $j;
    if (!empty($j['Image'])) $images[$j['Image']] = true;
  }

  // An image can carry compose labels of its own (LABEL in its Dockerfile), and its containers
  // inherit them. Compose itself stamps project, service and version on images it builds, but
  // never the folder or file labels, so an image carrying those is lying: its containers are skipped.
  $tainted = [];
  if ($images) {
    [, $ij] = run(array_merge(['docker', 'image', 'inspect', '--format', '{{.Id}} {{json .Config.Labels}}'], array_keys($images)));
    foreach (explode("\n", trim($ij)) as $line) {
      [$id, $lj] = array_pad(explode(' ', $line, 2), 2, 'null');
      foreach ((array)json_decode($lj, true) as $k => $_) {
        if ($k === 'com.docker.compose.project.working_dir' || $k === 'com.docker.compose.project.config_files') { $tainted[$id] = true; break; }
      }
    }
  }

  $out = [];
  foreach ($rows as $j) {
    $l = $j['Config']['Labels'] ?? [];
    $proj = (string)($l['com.docker.compose.project'] ?? '');
    $wd = (string)($l['com.docker.compose.project.working_dir'] ?? '');
    if ($proj === '' || isset($tainted[$j['Image'] ?? ''])) continue;
    if (!preg_match(NAME_RE, $proj) || $wd === '' || $wd[0] !== '/') continue;
    $wd = normPath($wd);
    $files = [];
    foreach (explode(',', (string)($l['com.docker.compose.project.config_files'] ?? '')) as $f) {
      if ($f !== '') $files[] = normPath(absPath($wd, $f));
    }
    if (!$files) continue;
    $cname = ltrim((string)($j['Name'] ?? ''), '/');
    $sig = $wd . "\n" . implode("\n", $files);
    if (!isset($out[$proj])) {
      $out[$proj] = ['workdir' => $wd, 'composeFiles' => $files, 'containers' => [], 'conflict' => null, 'sig' => $sig, 'first' => $cname];
    } elseif ($out[$proj]['sig'] !== $sig) {
      $out[$proj]['conflict'] = "containers {$out[$proj]['first']} and $cname both claim '$proj' but name different folders or compose files, so Stack Edit will not touch it";
    }
    $out[$proj]['containers'][] = $cname;
  }
  foreach ($out as &$p) {
    unset($p['sig'], $p['first']);
    $p['envFile'] = cmEnvPath($p['workdir']);
  }
  return $out;
}

function project(string $name): array {
  if (!preg_match(NAME_RE, $name)) fail('not a compose project name', 400);
  $all = projects();
  if (!isset($all[$name])) fail("no compose project named '$name'", 404);
  if ($all[$name]['conflict']) fail($all[$name]['conflict'], 409);
  return $all[$name];
}

/** The env file compose reads for interpolation: Compose Manager's, or .env in the project folder. */
function envPathOf(array $p): string { return $p['envFile'] ?? $p['workdir'] . '/.env'; }

/** docker compose argv for a project, optionally with one file (compose or env) swapped for a candidate. */
function composeArgs(string $name, array $p, ?string $swap = null, ?string $cand = null): array {
  $a = ['docker', 'compose', '-p', $name, '--project-directory', $p['workdir']];
  foreach ($p['composeFiles'] as $f) array_push($a, '-f', ($swap !== null && $f === $swap) ? $cand : $f);
  $env = $p['envFile'];
  if ($swap !== null && $swap === envPathOf($p)) $env = $cand;
  if ($env !== null) array_push($a, '--env-file', $env);
  return $a;
}

/** Resolve symlinks and confine. Returns [real path or null, reason it cannot be used or null]. */
function resolveFile(string $path): array {
  if (file_exists($path)) {
    $real = realpath($path);
  } elseif (is_link($path)) {
    return [null, 'it is a broken symlink'];
  } else {
    $d = realpath(dirname($path));
    if ($d === false) return [null, 'its folder does not exist'];
    $real = rtrim($d, '/') . '/' . basename($path);
  }
  if ($real === false) return [null, 'it cannot be resolved'];
  if (is_dir($real)) return [null, 'it is a folder'];
  foreach (ALLOWED_ROOTS as $r) if (strpos($real, $r) === 0) return [$real, null];
  return [null, "it resolves to $real; Stack Edit only opens files under /mnt or Compose Manager's projects folder"];
}

/** Why a file is read-only, or null: a git work tree is always editable; else the nearest marker wins. */
function markerReason(string $real, ?array $git): ?string {
  if ($git) return null;
  for ($d = dirname($real); ; $d = dirname($d)) {
    $m = "$d/" . READONLY_MARKER;
    if (is_file($m)) return trim((string)file_get_contents($m)) ?: "marked read-only by $m";
    if ($d === '/') return null;
  }
}

function textReason(string $real): ?string {
  if (!is_file($real)) return null;
  if (filesize($real) > MAX_BYTES) return 'it is larger than 1 MiB';
  if (!preg_match('//u', (string)file_get_contents($real))) return 'it is not UTF-8 text';
  return null;
}

/**
 * Git state for a file, from a repository at or below $base only. git status runs commands that the
 * repository's own config names (core.fsmonitor, filter drivers), and anything that can write to
 * the stack can plant that config, so status is not used: the file's hash, taken without filters,
 * is compared with the committed one. A .git above the stack (say /mnt/user/appdata/.git) is never
 * consulted.
 */
function gitInfo(string $real, string $base): ?array {
  static $hasGit = null;
  $hasGit ??= is_executable('/usr/bin/git');
  if (!$hasGit) return null;
  $base = realpath($base) ?: $base;
  $root = null;
  for ($d = dirname($real); under($d, $base); $d = dirname($d)) {
    if (is_dir("$d/.git")) { $root = $d; break; }
    if ($d === rtrim($base, '/') || $d === '/') break;
  }
  if ($root === null) return null;
  $git = ['/usr/bin/git', '--no-optional-locks', "--git-dir=$root/.git", "--work-tree=$root",
          '-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', '-c', "safe.directory=$root"];
  $env = ['PATH' => '/usr/bin:/bin', 'HOME' => '/nonexistent', 'GIT_CONFIG_NOSYSTEM' => '1',
          'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_TERMINAL_PROMPT' => '0'];
  [$c, $branch] = run(array_merge($git, ['rev-parse', '--abbrev-ref', 'HEAD']), $env);
  if ($c !== 0) return null;
  $rel = substr($real, strlen(rtrim($root, '/')) + 1);
  [$c, $old] = run(array_merge($git, ['rev-parse', '--verify', '--quiet', "HEAD:$rel"]), $env);
  if ($c === 0) {
    [$c, $new] = run(array_merge($git, ['hash-object', '--no-filters', '--', $real]), $env);
    $dirty = $c !== 0 || trim($new) !== trim($old);
  } else {
    // Not committed: new work, unless the repository ignores the file.
    [$c] = run(array_merge($git, ['check-ignore', '--quiet', '--', $real]), $env);
    $dirty = $c !== 0;
  }
  return ['root' => $root, 'branch' => trim($branch), 'dirty' => $dirty];
}

/** The files a project uses, each with what the editor needs to know about it. */
function projectFiles(string $name, array $p): array {
  $list = [];
  $add = function (string $path, string $kind, string $base) use (&$list, $p) {
    $path = normPath($path);
    if (isset($list[$path])) return;
    [$real, $why] = resolveFile($path);
    $git = $real ? gitInfo($real, $base) : null;
    $text = $real ? textReason($real) : null;
    $list[$path] = [
      'path' => $path,
      'real' => $real,
      'kind' => $kind,
      'exists' => $real !== null && is_file($real),
      'readable' => $real !== null && $text === null,
      'readonly' => $why ?? $text ?? ($real ? markerReason($real, $git) : null),
      'git' => $git,
      'outside' => !under($path, $p['workdir']),
    ];
  };
  foreach ($p['composeFiles'] as $f) $add($f, 'compose', $p['workdir']);
  $add(envPathOf($p), 'env', $p['workdir']);

  // env_file and build come from compose's own resolved view, so they match what it runs;
  // --profile '*' includes services in profiles, whose files are just as much part of the stack.
  // Interpolated config folds env_file into environment (losing the path, and pulling secrets
  // into memory), so env_file is read from the uninterpolated view and build from the full one.
  [$c, $o] = run(array_merge(composeArgs($name, $p), ['--profile', '*', 'config', '--no-interpolate', '--format', 'json']));
  if ($c === 0 && ($raw = json_decode($o, true))) {
    foreach (($raw['services'] ?? []) as $svc) {
      foreach ((array)($svc['env_file'] ?? []) as $ef) {
        $efPath = is_array($ef) ? (string)($ef['path'] ?? '') : (string)$ef;
        if ($efPath !== '' && strpos($efPath, '${') === false) $add(absPath($p['workdir'], $efPath), 'envfile', $p['workdir']);
      }
    }
  }
  [$c, $o, $e] = run(array_merge(composeArgs($name, $p), ['--profile', '*', 'config', '--format', 'json']));
  $configError = null;
  if ($c === 0 && ($cfg = json_decode($o, true))) {
    foreach (($cfg['services'] ?? []) as $svc) {
      $b = $svc['build'] ?? null;
      if (is_array($b) && !isset($b['dockerfile_inline'])) {
        $ctx = normPath(absPath($p['workdir'], (string)($b['context'] ?? '.')));
        $add(absPath($ctx, (string)($b['dockerfile'] ?? 'Dockerfile')), 'dockerfile', $ctx);
      }
    }
  } else {
    $configError = trim($e ?: $o);
  }
  return [array_values($list), $configError];
}

function allowedFile(string $name, array $p, string $path): array {
  [$files] = projectFiles($name, $p);
  foreach ($files as $f) if ($f['path'] === $path) return $f;
  fail('that file is not part of this stack', 403);
}

function rev(?string $real): string { return $real !== null && is_file($real) ? sha1_file($real) : ''; }

/** compose config -q with a candidate in place of one file. Returns the error text or null. */
function validate(string $name, array $p, array $f, string $content): ?string {
  if (!in_array($f['kind'], ['compose', 'env'], true)) return null;
  // The candidate sits next to the real file so relative include:, extends: and env paths resolve the same.
  $dir = dirname($f['real']);
  $cand = @tempnam($dir, '.stackedit-check-');
  if ($cand === false || dirname($cand) !== $dir) {
    if ($cand) @unlink($cand);
    return "could not write a check file in $dir";
  }
  try {
    file_put_contents($cand, $content);
    [$c, $o, $e] = run(array_merge(composeArgs($name, $p, $f['path'], $cand), ['config', '-q']));
  } finally {
    @unlink($cand);
  }
  return $c === 0 ? null : (trim(str_replace($cand, basename($f['path']), $e ?: $o)) ?: "docker compose config exited $c");
}

/** Copy the current version aside. Backups are keyed by the full path, so two Dockerfiles never share one. */
function backup(string $name, string $real): ?string {
  if (!is_file($real)) return null;
  $dir = BACKUPS . '/' . $name;
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) fail("could not create $dir; nothing was saved", 500);
  $key = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($real)) . '~' . substr(sha1($real), 0, 8) . '@';
  $stamp = date('Ymd-His') . sprintf('-%06d', (int)(fmod(microtime(true), 1) * 1e6));
  $dest = $dir . '/' . $key . $stamp;
  if (!copy($real, $dest)) fail('could not write the backup; nothing was saved', 500);
  $mine = array_values(array_filter(scandir($dir) ?: [], fn($n) => strncmp($n, $key, strlen($key)) === 0 && strlen($n) === strlen($key) + strlen($stamp)));
  sort($mine);
  foreach (array_slice($mine, 0, max(0, count($mine) - KEEP_BACKUPS)) as $o) @unlink("$dir/$o");
  return $dest;
}

/** Write through a temp file in the same directory, keeping the original owner and mode. */
function writeKeepingOwner(string $real, string $content, string $kind): void {
  $dir = dirname($real);
  $exists = is_file($real);
  $mode = $exists ? fileperms($real) & 0777 : (in_array($kind, ['env', 'envfile'], true) ? 0600 : 0644);
  $uid = $exists ? fileowner($real) : fileowner($dir);
  $gid = $exists ? filegroup($real) : filegroup($dir);
  $tmp = @tempnam($dir, '.stackedit-');
  if ($tmp === false || dirname($tmp) !== $dir) {
    if ($tmp) @unlink($tmp);
    fail("could not write in $dir; nothing was saved", 500);
  }
  if (file_put_contents($tmp, $content) === false || !chmod($tmp, $mode) || !chown($tmp, $uid) || !chgrp($tmp, $gid) || !rename($tmp, $real)) {
    @unlink($tmp);
    fail("could not replace $real; nothing was saved", 500);
  }
}

/** The work folder must be ours alone: a planted folder or symlink in /tmp would see candidates and logs. */
function ensureWork(): void {
  if (!file_exists(WORK) && !is_link(WORK)) @mkdir(WORK, 0700);
  clearstatcache();
  if (is_link(WORK) || !is_dir(WORK) || fileowner(WORK) !== posix_geteuid() || (fileperms(WORK) & 0077)) {
    fail(WORK . ' is not a private folder owned by this server; delete it and try again', 500);
  }
}

function logPath(string $name): string { return WORK . "/$name.log"; }

/** An apply is running if its log has no exit line and the shell that writes it is still alive. */
function applyRunning(string $log): bool {
  if (!is_file($log)) return false;
  $t = (string)file_get_contents($log);
  if (preg_match('/\[exit \d+\]\s*$/', $t)) return false;
  return preg_match('/^\[pid (\d+)\]$/m', $t, $m) && is_dir("/proc/{$m[1]}");
}

// ---- actions ----
$action = (string)($_POST['action'] ?? '');
$name = (string)($_POST['project'] ?? '');

switch ($action) {
  case 'map': {
    $map = [];
    foreach (projects() as $proj => $p) foreach ($p['containers'] as $c) $map[$c] = $proj;
    out(['ok' => true, 'map' => $map]);
  }

  case 'files': {
    $p = project($name);
    [$files, $configError] = projectFiles($name, $p);
    out(['ok' => true, 'project' => $name, 'workdir' => $p['workdir'], 'containers' => $p['containers'],
         'files' => $files, 'configError' => $configError,
         'builds' => (bool)array_filter($files, fn($f) => $f['kind'] === 'dockerfile')]);
  }

  case 'read': {
    $p = project($name);
    $f = allowedFile($name, $p, (string)($_POST['path'] ?? ''));
    $content = $f['readable'] && $f['exists'] ? (string)file_get_contents($f['real']) : '';
    out(['ok' => true, 'content' => $content, 'rev' => $f['readable'] && $f['exists'] ? sha1($content) : ''] + $f);
  }

  case 'save': {
    $p = project($name);
    $f = allowedFile($name, $p, (string)($_POST['path'] ?? ''));
    if ($f['readonly'] !== null) fail("read-only: {$f['readonly']}", 403);
    $real = $f['real'];
    $rev = (string)($_POST['rev'] ?? '');
    $content = (string)($_POST['content'] ?? '');
    if (strlen($content) > MAX_BYTES || !preg_match('//u', $content)) fail('the text must be UTF-8 and at most 1 MiB', 400);
    if ($rev !== rev($real)) fail('this file changed on disk since you opened it, so nothing was saved. Copy your edits if you need them, then press Reload to load the disk version.', 409, ['conflict' => true]);
    if (($err = validate($name, $p, $f, $content)) !== null) fail('docker compose rejected it, nothing was saved', 422, ['detail' => $err]);
    $bak = backup($name, $real);
    // Check again right before replacing: validation takes seconds, and the folder or file may have moved.
    [$again] = resolveFile($f['path']);
    if ($again !== $real || $rev !== rev($real)) fail('the file or its folder changed during the save, so nothing was written. Press Reload.', 409, ['conflict' => true]);
    writeKeepingOwner($real, $content, $f['kind']);
    out(['ok' => true, 'rev' => rev($real), 'backup' => $bak, 'git' => gitInfo($real, $f['kind'] === 'dockerfile' ? dirname($real) : $p['workdir'])]);
  }

  case 'apply': {
    $p = project($name);
    ensureWork();
    $lock = fopen(WORK . "/$name.lock", 'c');
    // The lock is inherited by the detached compose run, so it is held until that run ends, and a
    // killed run cannot leave a stale lock behind.
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) fail('an apply is already running for this stack', 409);
    $log = logPath($name);
    if (is_link($log)) fail("$log is a symlink; refusing to write it", 500);
    if (applyRunning($log)) fail('an apply is already running for this stack', 409);
    $up = array_merge(composeArgs($name, $p), ['up', '-d']);
    if (($_POST['build'] ?? '') === '1') $up[] = '--build';
    file_put_contents($log, '$ ' . implode(' ', $up) . "\n");
    // Detach so the request returns; the browser polls the log. Every word is escaped.
    $inner = 'echo "[pid $$]"; ' . implode(' ', array_map('escapeshellarg', $up)) . ' 2>&1; echo "[exit $?]"';
    [$c] = run(['setsid', 'sh', '-c', 'sh -c ' . escapeshellarg($inner) . ' >> ' . escapeshellarg($log) . ' 2>&1 &']);
    for ($i = 0; $c === 0 && $i < 30 && strpos((string)file_get_contents($log), '[pid ') === false; $i++) usleep(100000);
    if ($c !== 0 || strpos((string)file_get_contents($log), '[pid ') === false) fail('docker compose did not start', 500);
    out(['ok' => true]);
  }

  case 'log': {
    // Polled every second while an apply runs, so it only checks the name: the log path is
    // derived from it, and scanning every container per poll made each request take seconds.
    if (!preg_match(NAME_RE, $name)) fail('not a compose project name', 400);
    $log = logPath($name);
    $t = is_file($log) && !is_link($log) ? (string)file_get_contents($log) : '';
    preg_match('/\[exit (\d+)\]\s*$/', $t, $m);
    $done = isset($m[1]) || !applyRunning($log);
    $t = preg_replace('/^\[pid \d+\]\n/m', '', $t);
    if (strlen($t) > 65536) $t = "…\n" . substr($t, -65536);
    if ($done && !isset($m[1]) && $t !== '') $t .= "\n(docker compose stopped without reporting an exit code)";
    out(['ok' => true, 'log' => $t, 'done' => $done, 'exit' => isset($m[1]) ? (int)$m[1] : null]);
  }

  default:
    fail('unknown action');
}
