<?php
/* Stack Edit API. POST only; Unraid's prepend checks csrf_token before this runs.
 *
 * A stack is found from Docker's compose labels, so every stack counts, registered with
 * Compose Manager or not. The browser names a project and a path; the path is honoured only
 * if it is one of the files that project uses (compose files, .env, env_file, Dockerfiles).
 * Every command runs as an argv array through proc_open: no shell sees browser input.
 */
header('Content-Type: application/json');

const BACKUPS = '/boot/config/plugins/stack.edit/backups';
const WORK = '/tmp/stack.edit';
const KEEP_BACKUPS = 20;
const READONLY_MARKER = '.stack-edit-readonly';

function out(array $a, int $code = 200): void {
  http_response_code($code);
  echo json_encode($a, JSON_UNESCAPED_SLASHES);
  exit;
}
function fail(string $msg, int $code = 400): void { out(['ok' => false, 'error' => $msg], $code); }

/** Run argv without a shell. Returns [exit code, stdout, stderr]. */
function run(array $argv): array {
  $p = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  if (!is_resource($p)) return [127, '', "cannot run {$argv[0]}"];
  fclose($pipes[0]);
  $o = stream_get_contents($pipes[1]);
  $e = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  return [proc_close($p), $o, $e];
}

/** Every compose project on this host, from container labels: name => {workdir, files, containers}. */
function projects(): array {
  [$c, $ids] = run(['docker', 'ps', '-aq']);
  $ids = array_values(array_filter(explode("\n", trim($ids))));
  if ($c !== 0 || !$ids) return [];
  [, $js] = run(array_merge(['docker', 'inspect', '--format', '{{json .}}'], $ids));
  $out = [];
  foreach (explode("\n", trim($js)) as $line) {
    $j = json_decode($line, true);
    $l = $j['Config']['Labels'] ?? [];
    $proj = $l['com.docker.compose.project'] ?? '';
    $wd = $l['com.docker.compose.project.working_dir'] ?? '';
    if ($proj === '' || $wd === '') continue;
    $files = array_values(array_filter(explode(',', $l['com.docker.compose.project.config_files'] ?? '')));
    $out[$proj] ??= ['workdir' => $wd, 'composeFiles' => $files, 'containers' => []];
    $out[$proj]['containers'][] = ltrim($j['Name'] ?? '', '/');
  }
  return $out;
}

function project(string $name): array {
  $all = projects();
  if (!isset($all[$name])) fail("no compose project named '$name'", 404);
  return $all[$name];
}

/** docker compose argv for a project, optionally with one compose file swapped for a candidate. */
function composeArgs(string $name, array $p, ?string $swapFile = null, ?string $candidate = null): array {
  $a = ['docker', 'compose', '-p', $name, '--project-directory', $p['workdir']];
  foreach ($p['composeFiles'] as $f) array_push($a, '-f', ($swapFile !== null && $f === $swapFile) ? $candidate : $f);
  return $a;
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

/** Why a file is read-only, or null: a git work tree is always editable; else the nearest marker wins. */
function readonlyReason(string $path, ?array $git): ?string {
  if ($git) return null;
  for ($d = dirname($path); ; $d = dirname($d)) {
    $m = "$d/" . READONLY_MARKER;
    if (is_file($m)) return trim((string)file_get_contents($m)) ?: "marked read-only by $m";
    if ($d === '/' || $d === '.') return null;
  }
}

function gitInfo(string $path): ?array {
  static $hasGit = null;
  $hasGit ??= run(['which', 'git'])[0] === 0;
  if (!$hasGit) return null;
  $dir = is_dir(dirname($path)) ? dirname($path) : null;
  if (!$dir) return null;
  [$c, $root] = run(['git', '-C', $dir, 'rev-parse', '--show-toplevel']);
  if ($c !== 0) return null;
  [, $branch] = run(['git', '-C', $dir, 'rev-parse', '--abbrev-ref', 'HEAD']);
  [, $st] = run(['git', '-C', $dir, 'status', '--porcelain', '--', $path]);
  return ['root' => trim($root), 'branch' => trim($branch), 'dirty' => trim($st) !== ''];
}

/** The files a project uses, each with what the editor needs to know about it. */
function projectFiles(string $name, array $p): array {
  $list = [];
  $add = function (string $path, string $kind) use (&$list, $p) {
    $path = normPath($path);
    if (isset($list[$path])) return;
    $git = gitInfo($path);
    $list[$path] = [
      'path' => $path,
      'kind' => $kind,
      'exists' => is_file($path),
      'readonly' => readonlyReason($path, $git),
      'git' => $git,
      'outside' => strpos($path, rtrim($p['workdir'], '/') . '/') !== 0,
    ];
  };
  foreach ($p['composeFiles'] as $f) $add($f, 'compose');
  $add($p['workdir'] . '/.env', 'env');

  // env_file and build come from compose's own resolved view, so they match what it runs.
  // Interpolated config folds env_file into environment (losing the path, and pulling secrets
  // into memory), so env_file is read from the uninterpolated view and build from the full one.
  [$c, $o] = run(array_merge(composeArgs($name, $p), ['config', '--no-interpolate', '--format', 'json']));
  if ($c === 0 && ($raw = json_decode($o, true))) {
    foreach (($raw['services'] ?? []) as $svc) {
      foreach ((array)($svc['env_file'] ?? []) as $ef) {
        $efPath = is_array($ef) ? ($ef['path'] ?? '') : $ef;
        if ($efPath !== '' && strpos($efPath, '${') === false) $add(absPath($p['workdir'], $efPath), 'envfile');
      }
    }
  }
  [$c, $o, $e] = run(array_merge(composeArgs($name, $p), ['config', '--format', 'json']));
  $configError = null;
  if ($c === 0 && ($cfg = json_decode($o, true))) {
    foreach (($cfg['services'] ?? []) as $svc) {
      $b = $svc['build'] ?? null;
      if (is_array($b) && !isset($b['dockerfile_inline'])) {
        $ctx = absPath($p['workdir'], $b['context'] ?? '.');
        $add(absPath($ctx, $b['dockerfile'] ?? 'Dockerfile'), 'dockerfile');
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

function rev(string $path): string { return is_file($path) ? sha1_file($path) : ''; }

/** compose config -q with a candidate in place of one file. Returns the error text or null. */
function validate(string $name, array $p, array $file, string $content): ?string {
  if (!in_array($file['kind'], ['compose', 'env'], true)) return null;
  @mkdir(WORK, 0700, true);
  $cand = tempnam(WORK, 'cand');
  file_put_contents($cand, $content);
  $args = $file['kind'] === 'compose'
    ? composeArgs($name, $p, $file['path'], $cand)
    : array_merge(composeArgs($name, $p), ['--env-file', $cand]);
  [$c, $o, $e] = run(array_merge($args, ['config', '-q']));
  unlink($cand);
  return $c === 0 ? null : (trim(str_replace($cand, basename($file['path']), $e ?: $o)) ?: "docker compose config exited $c");
}

function backup(string $name, string $path): ?string {
  if (!is_file($path)) return null;
  $dir = BACKUPS . '/' . $name;
  @mkdir($dir, 0700, true);
  $base = basename($path);
  $dest = "$dir/$base." . date('Ymd-His');
  copy($path, $dest);
  $old = glob("$dir/$base.*") ?: [];
  sort($old);
  foreach (array_slice($old, 0, max(0, count($old) - KEEP_BACKUPS)) as $o) unlink($o);
  return $dest;
}

/** Write through a temp file in the same directory, keeping the original owner and mode. */
function writeKeepingOwner(string $path, string $content): void {
  $exists = is_file($path);
  $mode = $exists ? fileperms($path) & 0777 : 0644;
  $uid = $exists ? fileowner($path) : null;
  $gid = $exists ? filegroup($path) : null;
  $tmp = tempnam(dirname($path), '.stackedit');
  if ($tmp === false || file_put_contents($tmp, $content) === false) fail('could not write in ' . dirname($path), 500);
  chmod($tmp, $mode);
  if ($uid !== null) { chown($tmp, $uid); chgrp($tmp, $gid); }
  if (!rename($tmp, $path)) { @unlink($tmp); fail("could not replace $path", 500); }
}

function logPath(string $name): string { return WORK . '/' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $name) . '.log'; }

// ---- actions ----
$action = $_POST['action'] ?? '';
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
    $content = $f['exists'] ? file_get_contents($f['path']) : '';
    out(['ok' => true, 'content' => $content, 'rev' => rev($f['path'])] + $f);
  }

  case 'save': {
    $p = project($name);
    $f = allowedFile($name, $p, (string)($_POST['path'] ?? ''));
    if ($f['readonly'] !== null) fail("read-only: {$f['readonly']}", 403);
    if ((string)($_POST['rev'] ?? '') !== rev($f['path'])) fail('this file changed on disk since you opened it, so nothing was saved. Copy your edits if you need them, then press Reload to load the disk version.', 409);
    $content = (string)($_POST['content'] ?? '');
    if (($err = validate($name, $p, $f, $content)) !== null) out(['ok' => false, 'error' => 'docker compose rejected it, nothing was saved', 'detail' => $err], 422);
    $bak = backup($name, $f['path']);
    writeKeepingOwner($f['path'], $content);
    out(['ok' => true, 'rev' => rev($f['path']), 'backup' => $bak, 'git' => gitInfo($f['path'])]);
  }

  case 'apply': {
    $p = project($name);
    $log = logPath($name);
    if (is_file($log) && strpos((string)file_get_contents($log), '[exit ') === false && time() - filemtime($log) < 900) fail('an apply is already running for this stack', 409);
    @mkdir(WORK, 0700, true);
    $up = array_merge(composeArgs($name, $p), ['up', '-d']);
    if (($_POST['build'] ?? '') === '1') $up[] = '--build';
    file_put_contents($log, '$ ' . implode(' ', $up) . "\n");
    // Detach so the request returns; the browser polls the log. Every word is escaped.
    $cmd = '(' . implode(' ', array_map('escapeshellarg', $up)) . '; echo "[exit $?]") >> ' . escapeshellarg($log) . ' 2>&1 &';
    run(['setsid', 'sh', '-c', $cmd]);
    out(['ok' => true]);
  }

  case 'log': {
    project($name);
    $log = logPath($name);
    $t = is_file($log) ? (string)file_get_contents($log) : '';
    if (strlen($t) > 65536) $t = "…\n" . substr($t, -65536);
    preg_match('/\[exit (\d+)\]\s*$/', $t, $m);
    out(['ok' => true, 'log' => $t, 'done' => isset($m[1]), 'exit' => isset($m[1]) ? (int)$m[1] : null]);
  }

  default:
    fail('unknown action');
}
