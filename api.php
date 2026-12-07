<?php
// Zu- und Absagen-App – Server-Teil. Speichert alles in daten/speicher.php.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!is_file(__DIR__ . '/config.php')) { http_response_code(503); echo json_encode(['fehler' => 'config.php fehlt. Bitte config.example.php kopieren, in config.php umbenennen und den Vorstandscode eintragen.'], JSON_UNESCAPED_UNICODE); exit; }
require __DIR__ . '/config.php';
// Standardwerte, falls eine ältere config.php diese Einstellungen noch nicht enthält
$VORSTANDSCODE = $VORSTANDSCODE ?? '';
$AUFBEWAHRUNG_TAGE = $AUFBEWAHRUNG_TAGE ?? 365;
$EINLADUNG_GUELTIG_TAGE = $EINLADUNG_GUELTIG_TAGE ?? 60;

const STORE = __DIR__ . '/daten/speicher.php';
const LOCK  = __DIR__ . '/daten/speicher.lock';
const GUARD = "<?php exit; ?>\n";
const ALPHA = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const APP_VERSION = '3.1';   // Programmversion (für automatisches Neuladen der Seite)
const SCHEMA = 3;          // Datenformat-Version; ältere Daten werden beim Update automatisch umgewandelt

function out($data, int $status = 200): void { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $msg, int $status = 400): void { out(['fehler' => $msg], $status); }
function str($v, int $max): string { return mb_substr(trim(preg_replace('/\s+/u', ' ', is_string($v) ? $v : '') ?? ''), 0, $max); }
function newId(): string { return bin2hex(random_bytes(8)); }
function validId($v): bool { return is_string($v) && preg_match('/^[a-f0-9]{16}$/', $v) === 1; }
function validDate($v): bool { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1; }
function th(string $t): string { return hash('sha256', 'rhf|' . $t); }
function normInvite($v): string { return preg_replace('/[^A-Z0-9]/', '', strtoupper(is_string($v) ? $v : '')) ?? ''; }
function newInvite(): string { $c = ''; for ($i = 0; $i < 8; $i++) $c .= ALPHA[random_int(0, strlen(ALPHA) - 1)]; return $c; }
function slow(): void { usleep(900000); }

function load(): array {
  $empty = ['schema' => SCHEMA, 'teams' => [], 'events' => [], 'members' => [], 'answers' => [], 'invites' => []];
  if (!is_file(STORE)) return $empty;
  $json = json_decode(substr((string)file_get_contents(STORE), strlen(GUARD)), true);
  if (!is_array($json)) fail('Die Datendatei ist beschädigt. Bitte eine Sicherung aus dem Ordner "daten" zurückspielen.', 500);
  $json += ['schema' => 1, 'teams' => [], 'events' => [], 'members' => [], 'answers' => [], 'invites' => []];
  return $json;
}

// ---- Datenübernahme bei Updates ----
// Jede Änderung am Datenformat bekommt hier einen eigenen Schritt. Vorher wird
// automatisch eine Sicherungskopie daten/sicherung-vor-update-<datum>.php angelegt.
function migrate(array $s): array {
  if (($s['schema'] ?? 1) < 3) {
    // v1/v2 -> v3: Mannschaft war ein freier Text, jetzt eigene Mannschaften mit IDs (mehrere je Spieler/Termin).
    $byName = [];
    foreach ($s['teams'] as $t) $byName[mb_strtolower($t['name'])] = $t['id'];
    $map = function ($name) use (&$s, &$byName) {
      $name = str($name, 40); if ($name === '') return [];
      $k = mb_strtolower($name);
      if (!isset($byName[$k])) { $id = newId(); $s['teams'][$id] = ['id' => $id, 'name' => $name]; $byName[$k] = $id; }
      return [$byName[$k]];
    };
    foreach ($s['members'] as $id => $m) { if (!isset($m['teams'])) $s['members'][$id]['teams'] = $map($m['team'] ?? ''); unset($s['members'][$id]['team']); }
    foreach ($s['events'] as $id => $e) { if (!isset($e['teams'])) $s['events'][$id]['teams'] = $map($e['team'] ?? ''); unset($s['events'][$id]['team']); }
    $s['schema'] = 3;
  }
  return $s;
}
function ensureMigrated(): void {
  if (!is_file(STORE)) return;
  $s = load(); if (($s['schema'] ?? 1) >= SCHEMA) return;
  $lock = fopen(LOCK, 'c'); if (!$lock || !flock($lock, LOCK_EX)) fail('Speicher ist gerade belegt. Bitte erneut versuchen.', 503);
  $s = load();
  if (($s['schema'] ?? 1) < SCHEMA) {
    $backup = __DIR__ . '/daten/sicherung-vor-update-' . date('Y-m-d-His') . '.php';
    if (!copy(STORE, $backup)) fail('Sicherungskopie vor dem Update konnte nicht angelegt werden. Es wurde nichts verändert.', 500);
    save(migrate($s));
  }
  flock($lock, LOCK_UN);
}
function teamIds(array $s, $v): array {
  if (!is_array($v)) return [];
  return array_slice(array_values(array_unique(array_filter($v, fn($id) => is_string($id) && isset($s['teams'][$id])))), 0, 20);
}
function sortedTeams(array $s): array { $t = array_values($s['teams']); usort($t, fn($a, $b) => strcasecmp($a['name'], $b['name'])); return $t; }
function save(array $s): void {
  $tmp = STORE . '.' . newId() . '.tmp';
  if (file_put_contents($tmp, GUARD . json_encode($s, JSON_UNESCAPED_UNICODE)) === false || !rename($tmp, STORE)) {
    @unlink($tmp); fail('Speichern fehlgeschlagen. Ist der Ordner "daten" beschreibbar?', 500);
  }
}
function prune(array &$s, int $keepDays): void {
  $now = time();
  foreach ($s['invites'] as $k => $i) if (($i['expires'] ?? 0) < $now) unset($s['invites'][$k]);
  if ($keepDays <= 0) return;
  $cut = date('Y-m-d', $now - $keepDays * 86400);
  foreach ($s['events'] as $id => $e) if ($e['date'] < $cut) {
    unset($s['events'][$id]);
    foreach ($s['answers'] as $k => $a) if ($a['eventId'] === $id) unset($s['answers'][$k]);
  }
}
function publicMembers(array $s): array {
  return array_values(array_map(fn($m) => ['id' => $m['id'], 'name' => $m['name'], 'teams' => $m['teams'] ?? []], $s['members']));
}

if (strlen((string)$VORSTANDSCODE) < 8 || $VORSTANDSCODE === 'bitte-aendern') fail('Bitte zuerst in config.php einen eigenen Vorstandscode eintragen (mind. 8 Zeichen).', 503);

ensureMigrated();

// Ohne Anmeldung nur die Namen der Mannschaften (für das Anmeldeformular).
if (($_GET['action'] ?? '') === 'teams') out(['teams' => sortedTeams(load()), 'version' => APP_VERSION]);

// Wer fragt? Persönliche Zugänge (mehrere pro Gerät möglich, z. B. Eltern für Kinder) und/oder Vorstandscode.
$tokens = array_slice(array_values(array_filter(array_map('trim', explode(',', (string)($_SERVER['HTTP_X_ZUGANG'] ?? ''))), fn($t) => preg_match('/^[a-f0-9]{32}$/', $t) === 1)), 0, 10);
$vs = (string)($_SERVER['HTTP_X_VORSTANDSCODE'] ?? '');
$isAdmin = $vs !== '' && hash_equals((string)$VORSTANDSCODE, $vs);
if ($vs !== '' && !$isAdmin) slow();

// Liefert zu jedem gesendeten Zugang die Mitglieds-ID (oder null), in derselben Reihenfolge.
function mineMap(array $s, array $tokens): array {
  $byHash = []; foreach ($s['members'] as $m) $byHash[$m['tokenHash']] = $m['id'];
  return array_map(fn($t) => $byHash[th($t)] ?? null, $tokens);
}
function mine(array $s, array $tokens): array { return array_values(array_filter(mineMap($s, $tokens))); }

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
  $s = load(); $me = mine($s, $tokens);
  if (!$me && !$isAdmin) { if ($tokens) slow(); fail('Nicht angemeldet.', 401); }
  $res = ['version' => APP_VERSION, 'teams' => sortedTeams($s), 'events' => array_values($s['events']), 'members' => publicMembers($s), 'answers' => array_values($s['answers']), 'me' => $me, 'meMap' => mineMap($s, $tokens), 'admin' => $isAdmin];
  if ($isAdmin) { $inv = array_values($s['invites']); usort($inv, fn($a, $b) => $b['created'] <=> $a['created']); $res['invites'] = $inv; }
  out($res);
}
if ($method !== 'POST') fail('Nicht erlaubt.', 405);

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) fail('Ungültige Anfrage.');
$action = (string)($in['action'] ?? '');
if ($action === 'checkAdmin') { if (!$isAdmin) fail('Falscher Vorstandscode.', 403); out(['admin' => true]); }

$lock = fopen(LOCK, 'c');
if (!$lock || !flock($lock, LOCK_EX)) fail('Speicher ist gerade belegt. Bitte erneut versuchen.', 503);
$s = load();
prune($s, (int)$AUFBEWAHRUNG_TAGE);
$me = mine($s, $tokens);
$adminOnly = ['addEvents', 'deleteEvent', 'deleteMember', 'createInvites', 'deleteInvite', 'addTeam', 'renameTeam', 'deleteTeam'];
if (in_array($action, $adminOnly, true) && !$isAdmin) { slow(); fail('Dafür braucht es den Vorstandscode.', 403); }
$result = ['ok' => true];

switch ($action) {
  case 'register':
    $code = normInvite($in['invite'] ?? '');
    $name = str($in['name'] ?? '', 60);
    if ($name === '' || mb_strlen($name) < 2) fail('Bitte deinen Namen eintragen.');
    if ($code === '' || !isset($s['invites'][$code])) { slow(); fail('Diesen Einladungscode gibt es nicht oder er wurde schon benutzt.', 403); }
    if (count($s['members']) >= 500) fail('Zu viele Mitglieder.');
    unset($s['invites'][$code]);
    $token = bin2hex(random_bytes(16)); $id = newId();
    $s['members'][$id] = ['id' => $id, 'name' => $name, 'teams' => teamIds($s, $in['teams'] ?? []), 'tokenHash' => th($token), 'created' => time()];
    $result = ['ok' => true, 'token' => $token, 'id' => $id];
    break;
  case 'updateMe':
    $id = $in['memberId'] ?? null; if (!validId($id) || !in_array($id, $me, true)) fail('Nicht erlaubt.', 403);
    $name = str($in['name'] ?? '', 60); if (mb_strlen($name) < 2) fail('Bitte einen Namen eintragen.');
    $s['members'][$id]['name'] = $name; $s['members'][$id]['teams'] = teamIds($s, $in['teams'] ?? []);
    break;
  case 'deleteMe':
    $id = $in['memberId'] ?? null; if (!validId($id) || !in_array($id, $me, true)) fail('Nicht erlaubt.', 403);
    // fall through to the same deletion as deleteMember
  case 'deleteMember':
    $id = $in['memberId'] ?? ($in['id'] ?? null); if (!validId($id)) fail('Ungültige Kennung.');
    unset($s['members'][$id]);
    foreach ($s['answers'] as $k => $a) if ($a['memberId'] === $id) unset($s['answers'][$k]);
    break;
  case 'answer':
    $ev = $in['eventId'] ?? null; $m = $in['memberId'] ?? null;
    if (!validId($m) || !in_array($m, $me, true)) fail('Du kannst nur für dich selbst antworten.', 403);
    if (!validId($ev) || !isset($s['events'][$ev])) fail('Diesen Termin gibt es nicht mehr.');
    $st = (string)($in['status'] ?? '');
    if (!in_array($st, ['ja', 'nein', 'vielleicht', ''], true)) fail('Ungültige Antwort.');
    $k = $ev . '_' . $m; $old = $s['answers'][$k] ?? ['status' => '', 'comment' => ''];
    $s['answers'][$k] = ['eventId' => $ev, 'memberId' => $m,
      'status' => array_key_exists('status', $in) ? $st : $old['status'],
      'comment' => array_key_exists('comment', $in) ? str($in['comment'], 140) : $old['comment'], 'at' => time()];
    break;
  case 'addEvents':
    $list = $in['events'] ?? null;
    if (!is_array($list) || count($list) < 1 || count($list) > 52) fail('Ungültige Termine.');
    if (count($s['events']) + count($list) > 3000) fail('Zu viele Termine gespeichert. Bitte alte löschen.');
    foreach ($list as $e) {
      if (!is_array($e) || !validDate($e['date'] ?? null)) fail('Ungültiges Datum.');
      $id = newId();
      $s['events'][$id] = ['id' => $id, 'type' => str($e['type'] ?? 'Training', 20) ?: 'Training', 'teams' => teamIds($s, $e['teams'] ?? []),
        'date' => $e['date'], 'time' => preg_match('/^\d{2}:\d{2}$/', (string)($e['time'] ?? '')) ? $e['time'] : '',
        'title' => str($e['title'] ?? '', 80), 'place' => str($e['place'] ?? '', 120), 'note' => str($e['note'] ?? '', 200)];
    }
    break;
  case 'deleteEvent':
    $id = $in['id'] ?? null; if (!validId($id)) fail('Ungültige Kennung.');
    unset($s['events'][$id]);
    foreach ($s['answers'] as $k => $a) if ($a['eventId'] === $id) unset($s['answers'][$k]);
    break;
  case 'createInvites':
    $n = (int)($in['count'] ?? 1); if ($n < 1 || $n > 50) fail('Bitte 1 bis 50 Codes.');
    if (count($s['invites']) + $n > 300) fail('Zu viele offene Codes. Bitte alte löschen.');
    $note = str($in['note'] ?? '', 40); $new = [];
    for ($i = 0; $i < $n; $i++) {
      do { $c = newInvite(); } while (isset($s['invites'][$c]));
      $s['invites'][$c] = ['code' => $c, 'note' => $note, 'created' => time(), 'expires' => time() + max(1, (int)$EINLADUNG_GUELTIG_TAGE) * 86400];
      $new[] = $c;
    }
    $result = ['ok' => true, 'codes' => $new];
    break;
  case 'addTeam':
    $name = str($in['name'] ?? '', 40); if ($name === '') fail('Bitte einen Namen eintragen.');
    foreach ($s['teams'] as $t) if (mb_strtolower($t['name']) === mb_strtolower($name)) fail('Diese Mannschaft gibt es schon.');
    if (count($s['teams']) >= 50) fail('Zu viele Mannschaften.');
    $id = newId(); $s['teams'][$id] = ['id' => $id, 'name' => $name];
    break;
  case 'renameTeam':
    $id = $in['id'] ?? null; if (!validId($id) || !isset($s['teams'][$id])) fail('Diese Mannschaft gibt es nicht mehr.');
    $name = str($in['name'] ?? '', 40); if ($name === '') fail('Bitte einen Namen eintragen.');
    foreach ($s['teams'] as $t) if ($t['id'] !== $id && mb_strtolower($t['name']) === mb_strtolower($name)) fail('Diese Mannschaft gibt es schon.');
    $s['teams'][$id]['name'] = $name;
    break;
  case 'deleteTeam':
    $id = $in['id'] ?? null; if (!validId($id)) fail('Ungültige Kennung.');
    unset($s['teams'][$id]);
    foreach ($s['members'] as $k => $m) $s['members'][$k]['teams'] = array_values(array_diff($m['teams'] ?? [], [$id]));
    foreach ($s['events'] as $k => $e) $s['events'][$k]['teams'] = array_values(array_diff($e['teams'] ?? [], [$id]));
    break;
  case 'deleteInvite':
    unset($s['invites'][normInvite($in['code'] ?? '')]);
    break;
  default:
    fail('Unbekannte Aktion.');
}
save($s);
flock($lock, LOCK_UN);
out($result);
