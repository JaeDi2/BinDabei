<?php
// Zu- und Absagen-App – Server-Teil. Speichert alles in daten/speicher.php.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
if (!is_file(__DIR__ . '/config.php')) { http_response_code(503); echo json_encode(['fehler' => 'config.php fehlt. Bitte config.example.php kopieren, in config.php umbenennen und den Notfallcode (Variable $VORSTANDSCODE) eintragen.'], JSON_UNESCAPED_UNICODE); exit; }
require __DIR__ . '/config.php';
require __DIR__ . '/sperre.php';
require __DIR__ . '/push.php';
// Standardwerte, falls eine ältere config.php diese Einstellungen noch nicht enthält
$VORSTANDSCODE = $VORSTANDSCODE ?? '';
$VEREINSNAME = str($VEREINSNAME ?? 'Rollhockey Falkensee', 60);
$AUFBEWAHRUNG_TAGE = $AUFBEWAHRUNG_TAGE ?? 365;
$EINLADUNG_GUELTIG_TAGE = $EINLADUNG_GUELTIG_TAGE ?? 60;

const STORE = __DIR__ . '/daten/speicher.php';
const LOCK  = __DIR__ . '/daten/speicher.lock';
const GUARD = "<?php exit; ?>\n";
const ALPHA = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const APP_VERSION = '5.20';   // Programmversion (für automatisches Neuladen der Seite)
const SCHEMA = 5;          // Datenformat-Version; ältere Daten werden beim Update automatisch umgewandelt

function out($data, int $status = 200): void { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $msg, int $status = 400): void { out(['fehler' => $msg], $status); }
function str($v, int $max): string { return mb_substr(trim(preg_replace('/\s+/u', ' ', is_string($v) ? $v : '') ?? ''), 0, $max); }
function newId(): string { return bin2hex(random_bytes(8)); }
function validId($v): bool { return is_string($v) && preg_match('/^[a-f0-9]{16}$/', $v) === 1; }
function hhmm($t) { return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$t) ? (string)$t : ''; }
function validDate($v): bool { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1; }
function th(string $t): string { return hash('sha256', 'rhf|' . $t); }
function normInvite($v): string { return preg_replace('/[^A-Z0-9]/', '', strtoupper(is_string($v) ? $v : '')) ?? ''; }
function newInvite(): string { $c = ''; for ($i = 0; $i < 8; $i++) $c .= ALPHA[random_int(0, strlen(ALPHA) - 1)]; return $c; }
function slow(): void { usleep(900000); }

function load(): array {
  $empty = ['schema' => SCHEMA, 'sessions' => [], 'loginFails' => [], 'teams' => [], 'events' => [], 'members' => [], 'answers' => [], 'invites' => [], 'rides' => [], 'bring' => []];
  if (!is_file(STORE)) return $empty;
  $json = json_decode(substr((string)file_get_contents(STORE), strlen(GUARD)), true);
  if (!is_array($json)) fail('Die Datendatei ist beschädigt. Bitte eine Sicherung aus dem Ordner "daten" zurückspielen.', 500);
  $json += ['schema' => 1, 'sessions' => [], 'loginFails' => [], 'teams' => [], 'events' => [], 'members' => [], 'answers' => [], 'invites' => [], 'rides' => [], 'bring' => []];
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
  if (($s['schema'] ?? 1) < 4) {
    // v3 -> v4: Rollen, "spielt selbst mit" und Eltern-Kind-Verknüpfung je Mitglied.
    foreach ($s['members'] as $id => $m) {
      $s['members'][$id] += ['roles' => [], 'player' => true, 'guardians' => []];
    }
    $s['schema'] = 4;
  }
  if (($s['schema'] ?? 1) < 5) {
    // v4 -> v5: Fahrgemeinschaften und Mitbringlisten je Termin (neue, leere Bereiche).
    $s += ['rides' => [], 'bring' => []];
    $s['schema'] = 5;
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
// Spieler oder Trainer je Gruppe: 'coach' = Gruppen, die jemand trainiert. Sie gehören immer auch zu 'teams'.
function teamsAndCoach(array $s, array $in): array {
  $coach = teamIds($s, $in['coach'] ?? []);
  return [array_values(array_unique(array_merge(teamIds($s, $in['teams'] ?? []), $coach))), $coach];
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
  foreach ($s['sessions'] as $k => $x) if (($x['expires'] ?? 0) < $now) unset($s['sessions'][$k]);
  foreach ($s['handovers'] ?? [] as $k => $x) if (($x['expires'] ?? 0) < $now) unset($s['handovers'][$k]);
  foreach ($s['loginFails'] as $k => $x) if (($x['until'] ?? 0) < $now && ($x['at'] ?? 0) < $now - 3600) unset($s['loginFails'][$k]);
  if ($keepDays <= 0) return;
  $cut = date('Y-m-d', $now - $keepDays * 86400);
  foreach ($s['events'] as $id => $e) if ($e['date'] < $cut) {
    unset($s['events'][$id]);
    dropEventExtras($s, $id);
  }
}
function dropEventExtras(array &$s, string $id): void {
  foreach ($s['answers'] as $k => $a) if ($a['eventId'] === $id) unset($s['answers'][$k]);
  foreach ($s['rides'] as $k => $r) if ($r['eventId'] === $id) unset($s['rides'][$k]);
  foreach ($s['bring'] as $k => $b) if ($b['eventId'] === $id) unset($s['bring'][$k]);
}
function publicMembers(array $s): array {
  return array_values(array_map(fn($m) => ['id' => $m['id'], 'name' => $m['name'], 'teams' => $m['teams'] ?? [], 'coach' => $m['coach'] ?? [],
    'roles' => $m['roles'] ?? [], 'player' => $m['player'] ?? true, 'guardians' => $m['guardians'] ?? [],
    'hasLogin' => isset($m['login'])], $s['members']));
}

if (strlen((string)$VORSTANDSCODE) < 8 || $VORSTANDSCODE === 'bitte-aendern') fail('Bitte zuerst in config.php einen eigenen Notfallcode ($VORSTANDSCODE) eintragen (mind. 8 Zeichen).', 503);

ensureMigrated();

// Ohne Anmeldung nur die Namen der Mannschaften (für das Anmeldeformular).
if (($_GET['action'] ?? '') === 'teams') out(['teams' => sortedTeams(load()), 'version' => APP_VERSION, 'club' => $VEREINSNAME]);

// Wer fragt? Persönliche Zugänge (mehrere pro Gerät möglich, z. B. Eltern für Kinder) und/oder Vorstandscode.
$tokens = array_slice(array_values(array_filter(array_map('trim', explode(',', (string)($_SERVER['HTTP_X_ZUGANG'] ?? ''))), fn($t) => preg_match('/^[a-f0-9]{32}$/', $t) === 1)), 0, 10);
$vs = (string)($_SERVER['HTTP_X_VORSTANDSCODE'] ?? '');
// Gemeinsame Versuchssperre (sperre.php): nach 10 falschen Codes von einem Anschluss 15 Minuten Pause.
if ($vs !== '' && ($rest = sperreRest((string)$VORSTANDSCODE)) > 0) fail(sperreMeldung($rest), 429);
$isAdmin = $vs !== '' && hash_equals((string)$VORSTANDSCODE, $vs);
if ($vs !== '' && !$isAdmin) sperreFehler((string)$VORSTANDSCODE);
// Sitzung der Verwaltungs-Anmeldung (admin.html): Benutzername + Passwort eines Mitglieds mit Rolle.
$sess = (string)($_SERVER['HTTP_X_SITZUNG'] ?? '');
if (preg_match('/^[a-f0-9]{64}$/', $sess) !== 1) $sess = '';
const SESSION_HOURS = 12;
if ($vs !== '' && !$isAdmin) slow();

// Liefert zu jedem gesendeten Zugang die Mitglieds-ID (oder null), in derselben Reihenfolge.
function mineMap(array $s, array $tokens): array {
  $byHash = []; foreach ($s['members'] as $m) $byHash[$m['tokenHash']] = $m['id'];
  return array_map(fn($t) => $byHash[th($t)] ?? null, $tokens);
}
// Mitglied der gültigen Verwaltungs-Sitzung (admin-Anmeldung), solange es noch eine Rolle hat.
function sessIds(array $s): array {
  global $sess;
  if ($sess !== '' && ($x = $s['sessions'][th($sess)] ?? null) && ($x['expires'] ?? 0) > time()
      && isset($s['members'][$x['memberId']]) && ($s['members'][$x['memberId']]['roles'] ?? [])) return [$x['memberId']];
  return [];
}
// Befristete Sitzung nach Eingabe des Notfallcodes (der Code selbst bleibt nicht im Browser).
function notfallSess(array $s): bool {
  global $sess;
  return $sess !== '' && ($x = $s['sessions'][th($sess)] ?? null) && !empty($x['notfall']) && ($x['expires'] ?? 0) > time();
}
function mine(array $s, array $tokens): array {
  return array_values(array_unique(array_merge(array_values(array_filter(mineMap($s, $tokens))), sessIds($s))));
}
function loginName($v): string { return mb_strtolower(trim(is_string($v) ? $v : '')); }

// ---- Rollen und Rechte ----
// Rollen vergibt die Abteilungsleitung. Verwaltungsrechte gibt es nur über die Verwaltungs-Anmeldung (Benutzername + Passwort)
// oder den Vorstandscode aus config.php (Notfallzugang), nicht über den normalen Mitglieder-Zugang.
const ROLES = ['vorstand', 'trainer', 'material'];
const PERMS = [
  'verwaltung' => ['vorstand'],             // Mitglieder, Rollen, Mannschaften
  'termine'    => ['vorstand', 'trainer'],  // Termine anlegen und löschen
  'einladen'   => ['vorstand', 'trainer'],  // Einladungscodes erzeugen
  'material'   => ['vorstand', 'material'], // Vereinsmaterial (folgt)
];
function perms(array $s, array $me, bool $isAdmin): array {
  if ($isAdmin) return array_keys(PERMS);
  $roles = [];
  foreach (sessIds($s) as $id) foreach ($s['members'][$id]['roles'] ?? [] as $r) $roles[$r] = true;
  return array_values(array_filter(array_keys(PERMS), fn($p) => (bool)array_intersect(PERMS[$p], array_keys($roles))));
}
// Für wen darf man handeln? Für die eigenen Profile und für verknüpfte Kinder.
function actable(array $s, array $me): array {
  $ids = $me;
  foreach ($s['members'] as $m) if (array_intersect($m['guardians'] ?? [], $me)) $ids[] = $m['id'];
  return array_values(array_unique($ids));
}
function removeMember(array &$s, string $id): void {
  unset($s['members'][$id]);
  foreach ($s['sessions'] as $k => $x) if ($x['memberId'] === $id) unset($s['sessions'][$k]);
  foreach ($s['answers'] as $k => $a) if ($a['memberId'] === $id) unset($s['answers'][$k]);
  foreach ($s['rides'] as $k => $r) {
    if ($r['driverId'] === $id) { unset($s['rides'][$k]); continue; }
    $s['rides'][$k]['riders'] = array_values(array_diff($r['riders'] ?? [], [$id]));
  }
  foreach ($s['bring'] as $k => $b) {
    $s['bring'][$k]['takers'] = array_values(array_diff($b['takers'] ?? [], [$id]));
    if (($b['by'] ?? null) === $id) $s['bring'][$k]['by'] = null;
  }
  foreach ($s['inventory'] ?? [] as $k => $it) if (($it['checkout']['memberId'] ?? null) === $id) $s['inventory'][$k]['checkout']['memberId'] = null;
  foreach ($s['members'] as $k => $m) $s['members'][$k]['guardians'] = array_values(array_diff($m['guardians'] ?? [], [$id]));
  // Inventar (inventory-api.php) behalten, aber keine verwaiste Zuordnung zu gelöschten Mitgliedern hinterlassen.
  foreach ($s['inventory'] ?? [] as $k => $it) if (($it['assignedMemberId'] ?? null) === $id) $s['inventory'][$k]['assignedMemberId'] = null;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
  $s = load(); $me = mine($s, $tokens); $isAdmin = $isAdmin || notfallSess($s);
  if (!$me && !$isAdmin) { if ($tokens) slow(); fail('Nicht angemeldet.', 401); }
  $perms = perms($s, $me, $isAdmin);
  $res = ['version' => APP_VERSION, 'teams' => sortedTeams($s), 'events' => array_values($s['events']), 'members' => publicMembers($s),
    'answers' => array_values($s['answers']), 'rides' => array_values($s['rides']), 'bring' => array_values($s['bring']), 'me' => $me, 'meMap' => mineMap($s, $tokens), 'actAs' => actable($s, $me),
    'perms' => $perms, 'admin' => $isAdmin, 'roles' => ROLES, 'club' => $VEREINSNAME, 'loginUsers' => (object)[]];
  // Eigene Benutzernamen (nur für Profile, deren Zugang auf diesem Gerät liegt), damit "Mein Profil" sie anzeigen kann.
  $lu = []; foreach (array_filter(mineMap($s, $tokens)) as $id) if (isset($s['members'][$id]['login'])) $lu[$id] = $s['members'][$id]['login']['user'];
  if ($lu) $res['loginUsers'] = $lu;
  // E-Mail für Erinnerungen: nur die eigene, nur auf dem eigenen Gerät sichtbar.
  $em = []; foreach (array_filter(mineMap($s, $tokens)) as $id) if (!empty($s['members'][$id]['remindEmail'])) $em[$id] = $s['members'][$id]['remindEmail'];
  $res['remindEmails'] = (object)$em;
  if ($sess !== '' && ($x = $s['sessions'][th($sess)] ?? null) && in_array($x['memberId'], $me, true)) $res['sessionMember'] = $x['memberId'];
  // Material, das den eigenen Profilen oder den eigenen Kindern fest zugeordnet ist (für Eltern sichtbar).
  $acts = actable($s, $me); $mi = [];
  foreach ($s['inventory'] ?? [] as $it) if (empty($it['retired']) && in_array($it['assignedMemberId'] ?? null, $acts, true))
    $mi[] = ['id' => $it['id'], 'checkout' => $it['checkout'] ?? null, 'color' => $it['color'] ?? '', 'inventoryNumber' => $it['inventoryNumber'], 'category' => $it['category'] ?? '', 'name' => $it['name'], 'size' => $it['size'] ?? '',
      'condition' => $it['condition'] ?? '', 'location' => $it['location'] ?? '', 'assignedMemberId' => $it['assignedMemberId']];
  $res['myInventory'] = $mi;
  if (($_GET['action'] ?? '') === 'pushKey') { try { $d = pushWith(fn() => false); out(['key' => $d['vapid']['pub']]); } catch (Throwable $e) { fail('Mitteilungen sind auf diesem Server nicht möglich.', 500); } }
  if (in_array('einladen', $perms, true)) { $inv = array_values($s['invites']); usort($inv, fn($a, $b) => $b['created'] <=> $a['created']); $res['invites'] = $inv; }
  out($res);
}
if ($method !== 'POST') fail('Nicht erlaubt.', 405);

// Anfragegröße begrenzen: 8 MB (Wiederherstellung aus Sicherung), sonst reichen wenige KB.
$rawIn = (string)file_get_contents('php://input', false, null, 0, 8 * 1024 * 1024 + 1);
if (strlen($rawIn) > 8 * 1024 * 1024) fail('Die Anfrage ist zu groß.', 413);
$in = json_decode($rawIn, true);
if (!is_array($in)) fail('Ungültige Anfrage.');
$action = (string)($in['action'] ?? '');
if ($action === 'register' && $tokens === [] && isset($in['asChildOf'])) fail('Nicht erlaubt.', 403);

$lock = fopen(LOCK, 'c');
if (!$lock || !flock($lock, LOCK_EX)) fail('Speicher ist gerade belegt. Bitte erneut versuchen.', 503);
$s = load();
$isAdmin = $isAdmin || notfallSess($s);
prune($s, (int)$AUFBEWAHRUNG_TAGE);
$me = mine($s, $tokens);
$perms = perms($s, $me, $isAdmin);
$canAct = actable($s, $me);
$need = ['addEvents' => 'termine', 'deleteEvent' => 'termine', 'updateEvent' => 'termine', 'createInvites' => 'einladen', 'deleteInvite' => 'einladen', 'setInviteNote' => 'einladen',
  'deleteMember' => 'verwaltung', 'setRoles' => 'verwaltung', 'addTeam' => 'verwaltung', 'renameTeam' => 'verwaltung', 'deleteTeam' => 'verwaltung', 'restoreMerge' => 'verwaltung', 'mergeDuplicates' => 'termine', 'setMemberTeams' => 'termine', 'resetToken' => 'verwaltung', 'setGuardians' => 'verwaltung', 'editMember' => 'verwaltung'];
if (isset($need[$action]) && !in_array($need[$action], $perms, true)) { slow(); fail('Dafür fehlt dir die Berechtigung.', 403); }
$result = ['ok' => true];

switch ($action) {
  case 'register':
    $code = normInvite($in['invite'] ?? '');
    $name = str($in['name'] ?? '', 60);
    if ($name === '' || mb_strlen($name) < 2) fail('Bitte deinen Namen eintragen.');
    if ($code === '' || !isset($s['invites'][$code])) { slow(); fail('Diesen Einladungscode gibt es nicht oder er wurde schon benutzt.', 403); }
    if (count($s['members']) >= 500) fail('Zu viele Mitglieder.');
    // Meldet ein angemeldetes Mitglied eine weitere Person als sein Kind an, wird es automatisch als Elternteil verknüpft.
    $parent = $in['asChildOf'] ?? null;
    if ($parent !== null && (!validId($parent) || !in_array($parent, $me, true))) fail('Nicht erlaubt.', 403);
    $forChild = $s['invites'][$code]['forChild'] ?? null;
    $invRole = $s['invites'][$code]['role'] ?? null;
    unset($s['invites'][$code]);
    $token = bin2hex(random_bytes(16)); $id = newId();
    [$tms, $coach] = teamsAndCoach($s, $in);
    $s['members'][$id] = ['id' => $id, 'name' => $name, 'teams' => $tms, 'coach' => $coach, 'tokenHash' => th($token), 'created' => time(),
      'roles' => in_array($invRole, ROLES, true) ? [$invRole] : [], 'player' => ($in['player'] ?? true) !== false, 'guardians' => $parent ? [$parent] : []];
    // Einladung für ein Elternteil eines bestimmten Kindes: automatisch verknüpfen.
    if ($forChild && isset($s['members'][$forChild]) && count($s['members'][$forChild]['guardians'] ?? []) < 4) $s['members'][$forChild]['guardians'][] = $id;
    $result = ['ok' => true, 'token' => $token, 'id' => $id, 'linkedChild' => ($forChild && isset($s['members'][$forChild])) ? $s['members'][$forChild]['name'] : null];
    break;
  case 'updateMe':
    $id = $in['memberId'] ?? null; if (!validId($id) || !in_array($id, $canAct, true)) fail('Nicht erlaubt.', 403);
    $name = str($in['name'] ?? '', 60); if (mb_strlen($name) < 2) fail('Bitte einen Namen eintragen.');
    $s['members'][$id]['name'] = $name; [$s['members'][$id]['teams'], $s['members'][$id]['coach']] = teamsAndCoach($s, $in);
    if (array_key_exists('player', $in)) $s['members'][$id]['player'] = $in['player'] !== false;
    break;
  case 'deleteMe':
    $id = $in['memberId'] ?? null; if (!validId($id) || !in_array($id, $canAct, true)) fail('Nicht erlaubt.', 403);
    removeMember($s, $id);
    break;
  case 'deleteMember':
    $id = $in['memberId'] ?? ($in['id'] ?? null); if (!validId($id)) fail('Ungültige Kennung.');
    removeMember($s, $id);
    break;
  case 'setLogin':
    // Mitglied mit Rolle legt sich Benutzername und Passwort für die Verwaltungs-Anmeldung fest (nur über den eigenen Zugang).
    $id = $in['memberId'] ?? null;
    if (!validId($id) || !in_array($id, mine($s, $tokens), true) || !in_array($id, array_values(array_filter(mineMap($s, $tokens))), true)) fail('Nicht erlaubt.', 403);
    if (!($s['members'][$id]['roles'] ?? [])) fail('Nur Mitglieder mit einer Rolle (Abteilungsleitung, Trainer, Material) brauchen einen Verwaltungs-Zugang.');
    $user = loginName($in['user'] ?? '');
    if (preg_match('/^[a-z0-9._-]{3,30}$/', $user) !== 1) fail('Benutzername: 3 bis 30 Zeichen, nur Buchstaben a-z, Ziffern, Punkt, Strich.');
    foreach ($s['members'] as $m) if ($m['id'] !== $id && ($m['login']['user'] ?? '') === $user) fail('Dieser Benutzername ist schon vergeben.');
    $pw = (string)($in['password'] ?? '');
    if (mb_strlen($pw) < 10) fail('Das Passwort braucht mindestens 10 Zeichen.');
    $s['members'][$id]['login'] = ['user' => $user, 'hash' => password_hash($pw, PASSWORD_DEFAULT), 'set' => time()];
    foreach ($s['sessions'] as $k => $x) if ($x['memberId'] === $id) unset($s['sessions'][$k]); // alte Sitzungen beenden
    break;
  case 'removeLogin':
    $id = $in['memberId'] ?? null;
    if (!validId($id) || !isset($s['members'][$id])) fail('Ungültige Kennung.');
    if (!in_array($id, $me, true) && !in_array('verwaltung', $perms, true)) fail('Nicht erlaubt.', 403);
    unset($s['members'][$id]['login']);
    foreach ($s['sessions'] as $k => $x) if ($x['memberId'] === $id) unset($s['sessions'][$k]);
    break;
  case 'adminLogin':
    $user = loginName($in['user'] ?? ''); $pw = (string)($in['password'] ?? '');
    // Sperre je Benutzername UND Anschluss: Fremde können so niemanden aussperren. Dazu die gemeinsame Sperre je Anschluss.
    if (($rest = sperreRest((string)$VORSTANDSCODE)) > 0) fail(sperreMeldung($rest), 429);
    $fk = $user . '|' . sperreKey((string)$VORSTANDSCODE);
    $f = $s['loginFails'][$fk] ?? ['n' => 0, 'until' => 0, 'at' => 0];
    if ($user !== '' && ($f['until'] ?? 0) > time()) { save($s); fail('Zu viele Fehlversuche. Bitte in ' . ceil(($f['until'] - time()) / 60) . ' Minuten erneut versuchen.', 429); }
    $hit = null;
    foreach ($s['members'] as $m) if ($user !== '' && ($m['login']['user'] ?? '') === $user) $hit = $m;
    $okPw = $hit && password_verify($pw, $hit['login']['hash']);
    if (!$okPw || !($hit['roles'] ?? [])) {
      if ($user !== '') { $f['n'] = ($f['n'] ?? 0) + 1; $f['at'] = time(); if ($f['n'] >= 5) { $f['until'] = time() + 15 * 60; $f['n'] = 0; } $s['loginFails'][$fk] = $f; save($s); }
      sperreFehler((string)$VORSTANDSCODE);
      slow(); fail($okPw ? 'Du hast keine Verwaltungsrolle mehr.' : 'Benutzername oder Passwort stimmt nicht.', 403);
    }
    unset($s['loginFails'][$fk]);
    $tok = bin2hex(random_bytes(32));
    $s['sessions'][th($tok)] = ['memberId' => $hit['id'], 'expires' => time() + SESSION_HOURS * 3600];
    $result = ['ok' => true, 'session' => $tok, 'name' => $hit['name']];
    break;
  case 'redeemHandover':
    // Einmal-Anmeldelink einlösen: erst jetzt entsteht der dauerhafte Zugang, der Link ist danach verbraucht.
    if (($rest = sperreRest((string)$VORSTANDSCODE)) > 0) fail(sperreMeldung($rest), 429);
    $c = normInvite($in['code'] ?? ''); $h = $s['handovers'][$c] ?? null;
    if (!$h || $h['expires'] < time() || !isset($s['members'][$h['memberId']])) { sperreFehler((string)$VORSTANDSCODE); slow(); fail('Dieser Anmeldelink ist abgelaufen oder wurde schon benutzt. Bitte bei der Abteilungsleitung einen neuen anfordern.', 403); }
    unset($s['handovers'][$c]);
    $token = bin2hex(random_bytes(16)); $s['members'][$h['memberId']]['tokenHash'] = th($token);
    $result = ['ok' => true, 'token' => $token, 'id' => $h['memberId']];
    break;
  case 'checkAdmin':
    // Notfallcode richtig: befristete Sitzung (2 Stunden) statt den Code im Browser zu speichern.
    if (!$isAdmin || $vs === '') fail('Falscher Notfallcode.', 403);
    $tok = bin2hex(random_bytes(32));
    $s['sessions'][th($tok)] = ['memberId' => null, 'notfall' => true, 'expires' => time() + 2 * 3600];
    $result = ['ok' => true, 'admin' => true, 'session' => $tok];
    break;
  case 'adminLogout':
    if ($sess !== '') unset($s['sessions'][th($sess)]);
    break;
  case 'resetToken':
    // Neuer Zugangscode, z. B. bei neuem oder verlorenem Handy. Der alte Code gilt danach nicht mehr.
    $mid = $in['memberId'] ?? null; if (!validId($mid) || !isset($s['members'][$mid])) fail('Dieses Mitglied gibt es nicht mehr.');
    // Statt des dauerhaften Zugangs gibt es einen Einmal-Code für einen Anmeldelink: gilt einmal und 3 Tage.
    $s['members'][$mid]['tokenHash'] = th(bin2hex(random_bytes(16)));
    $s['handovers'] = array_filter($s['handovers'] ?? [], fn($h) => $h['memberId'] !== $mid);
    do { $c = newInvite(); } while (isset($s['handovers'][$c]) || isset($s['invites'][$c]));
    $s['handovers'][$c] = ['memberId' => $mid, 'expires' => time() + 3 * 86400];
    $result = ['ok' => true, 'code' => $c, 'expires' => $s['handovers'][$c]['expires']];
    break;
  case 'setGuardians':
    $mid = $in['memberId'] ?? null; if (!validId($mid) || !isset($s['members'][$mid])) fail('Dieses Mitglied gibt es nicht mehr.');
    $g = array_values(array_unique(array_filter(is_array($in['guardians'] ?? null) ? $in['guardians'] : [], fn($x) => is_string($x) && $x !== $mid && isset($s['members'][$x]))));
    if (count($g) > 4) fail('Höchstens 4 Eltern je Kind.');
    $s['members'][$mid]['guardians'] = $g;
    break;
  case 'editMember':
    // Abteilungsleitung: Name, „spielt mit“, Eltern und Kinder eines Mitglieds korrigieren.
    $mid = $in['memberId'] ?? null; if (!validId($mid) || !isset($s['members'][$mid])) fail('Dieses Mitglied gibt es nicht mehr.');
    $name = str($in['name'] ?? '', 60); if (mb_strlen($name) < 2) fail('Bitte einen Namen eintragen.');
    $ids = fn($a) => array_values(array_unique(array_filter(is_array($a) ? $a : [], fn($x) => is_string($x) && $x !== $mid && isset($s['members'][$x]))));
    $g = $ids($in['guardians'] ?? []); $c = $ids($in['children'] ?? []);
    if (array_intersect($g, $c)) fail('Eine Person kann nicht zugleich Elternteil und Kind sein.');
    if (count($g) > 4) fail('Höchstens 4 Eltern je Kind.');
    $s['members'][$mid]['name'] = $name;
    if (array_key_exists('player', $in)) $s['members'][$mid]['player'] = $in['player'] !== false;
    $s['members'][$mid]['guardians'] = $g;
    foreach ($s['members'] as $k => $x) {
      if ($k === $mid) continue;
      $gs = array_values(array_diff($x['guardians'] ?? [], [$mid]));
      if (in_array($k, $c, true)) { if (count($gs) >= 4) fail('Höchstens 4 Eltern je Kind.'); $gs[] = $mid; }
      $s['members'][$k]['guardians'] = $gs;
    }
    break;
  case 'setMemberTeams':
    $mid = $in['memberId'] ?? null; if (!validId($mid) || !isset($s['members'][$mid])) fail('Dieses Mitglied gibt es nicht mehr.');
    [$s['members'][$mid]['teams'], $s['members'][$mid]['coach']] = teamsAndCoach($s, $in);
    break;
  case 'setRoles':
    $id = $in['memberId'] ?? null; if (!validId($id) || !isset($s['members'][$id])) fail('Dieses Mitglied gibt es nicht mehr.');
    $roles = is_array($in['roles'] ?? null) ? array_values(array_intersect(ROLES, $in['roles'])) : [];
    $s['members'][$id]['roles'] = $roles;
    if (!$roles) foreach ($s['sessions'] as $k => $x) if ($x['memberId'] === $id) unset($s['sessions'][$k]);
    break;
  case 'linkChild':
    // Ein Elternteil verknüpft ein bereits angemeldetes Kind über dessen persönlichen Zugangscode.
    $parent = $in['parentId'] ?? null; if (!validId($parent) || !in_array($parent, $me, true)) fail('Nicht erlaubt.', 403);
    $ct = strtolower(trim((string)($in['childToken'] ?? '')));
    $child = null; if (preg_match('/^[a-f0-9]{32}$/', $ct)) foreach ($s['members'] as $m) if ($m['tokenHash'] === th($ct)) $child = $m['id'];
    if (!$child) { slow(); fail('Diesen Zugangscode gibt es nicht.', 403); }
    if ($child === $parent) fail('Du kannst dich nicht mit dir selbst verknüpfen.');
    $g = $s['members'][$child]['guardians'] ?? [];
    if (!in_array($parent, $g, true)) { if (count($g) >= 4) fail('Es sind schon 4 Eltern verknüpft.'); $g[] = $parent; }
    $s['members'][$child]['guardians'] = $g;
    $result = ['ok' => true, 'childId' => $child];
    break;
  case 'unlinkChild':
    $child = $in['childId'] ?? null; $parent = $in['parentId'] ?? null;
    if (!validId($child) || !validId($parent) || !isset($s['members'][$child])) fail('Ungültige Kennung.');
    if (!in_array($parent, $me, true) && !in_array($child, $me, true) && !in_array('verwaltung', $perms, true)) fail('Nicht erlaubt.', 403);
    $s['members'][$child]['guardians'] = array_values(array_diff($s['members'][$child]['guardians'] ?? [], [$parent]));
    break;
  case 'answer':
    $ev = $in['eventId'] ?? null; $m = $in['memberId'] ?? null;
    if (!validId($m) || !in_array($m, $canAct, true)) fail('Du kannst nur für dich selbst oder deine Kinder antworten.', 403);
    if (!validId($ev) || !isset($s['events'][$ev])) fail('Diesen Termin gibt es nicht mehr.');
    if (!empty($s['events'][$ev]['cancelled'])) fail('Dieser Termin fällt aus.');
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
        'date' => $e['date'], 'time' => hhmm($e['time'] ?? ''), 'meet' => hhmm($e['meet'] ?? ''), 'end' => hhmm($e['end'] ?? ''),
        'title' => str($e['title'] ?? '', 80), 'place' => str($e['place'] ?? '', 120), 'note' => str($e['note'] ?? '', 200)];
    }
    break;
  case 'updateEvent':
    $id = $in['id'] ?? null; if (!validId($id) || !isset($s['events'][$id])) fail('Diesen Termin gibt es nicht mehr.');
    $e = $s['events'][$id];
    foreach (['time', 'meet', 'end'] as $k) if (array_key_exists($k, $in)) $e[$k] = hhmm($in[$k]);
    if (array_key_exists('teams', $in)) $e['teams'] = teamIds($s, $in['teams']);
    if (array_key_exists('type', $in) && in_array($in['type'], ['Training', 'Spiel', 'Turnier', 'Sonstiges'], true)) $e['type'] = $in['type'];
    if (array_key_exists('date', $in) && validDate($in['date'])) $e['date'] = $in['date'];
    foreach (['title' => 80, 'place' => 120, 'note' => 200] as $k => $max) if (array_key_exists($k, $in)) $e[$k] = str($in[$k], $max);
    if (array_key_exists('cancelled', $in)) $e['cancelled'] = (bool)$in['cancelled'];
    $s['events'][$id] = $e;
    break;
  case 'deleteEvent':
    $id = $in['id'] ?? null; if (!validId($id)) fail('Ungültige Kennung.');
    unset($s['events'][$id]);
    dropEventExtras($s, $id);
    break;
  case 'createInvites':
    $n = (int)($in['count'] ?? 1); if ($n < 1 || $n > 50) fail('Bitte 1 bis 50 Codes.');
    if (count($s['invites']) + $n > 300) fail('Zu viele offene Codes. Bitte alte löschen.');
    $note = str($in['note'] ?? '', 60); $new = [];
    $fc = $in['forChild'] ?? null;
    if ($fc !== null && (!validId($fc) || !isset($s['members'][$fc]) || !in_array('verwaltung', $perms, true))) fail('Nicht erlaubt.', 403);
    // Einladung mit Rolle (z. B. Trainer): nur die Abteilungsleitung, denn nur sie vergibt Rollen.
    $role = $in['role'] ?? null;
    if ($role !== null && (!in_array($role, ['trainer', 'material'], true) || !in_array('verwaltung', $perms, true))) fail('Nicht erlaubt.', 403);
    for ($i = 0; $i < $n; $i++) {
      do { $c = newInvite(); } while (isset($s['invites'][$c]));
      $s['invites'][$c] = ['code' => $c, 'note' => $note, 'created' => time(), 'expires' => time() + max(1, (int)$EINLADUNG_GUELTIG_TAGE) * 86400] + ($fc ? ['forChild' => $fc] : []) + ($role ? ['role' => $role] : []);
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
    foreach ($s['members'] as $k => $m) { $s['members'][$k]['teams'] = array_values(array_diff($m['teams'] ?? [], [$id])); $s['members'][$k]['coach'] = array_values(array_diff($m['coach'] ?? [], [$id])); }
    foreach ($s['events'] as $k => $e) $s['events'][$k]['teams'] = array_values(array_diff($e['teams'] ?? [], [$id]));
    break;
  case 'setInviteNote':
    // Notiz, wem der Code geschickt wurde. Verschwindet mit dem Code (eingelöst, gelöscht, abgelaufen).
    $c = normInvite($in['code'] ?? ''); if (!isset($s['invites'][$c])) fail('Diesen Code gibt es nicht mehr.');
    $s['invites'][$c]['note'] = str($in['note'] ?? '', 60);
    break;
  case 'deleteInvite':
    unset($s['invites'][normInvite($in['code'] ?? '')]);
    break;
  // ---- Fahrgemeinschaften ----
  case 'offerRide':
    $ev = $in['eventId'] ?? null; $d = $in['driverId'] ?? null;
    if (!validId($ev) || !isset($s['events'][$ev])) fail('Diesen Termin gibt es nicht mehr.');
    if (!validId($d) || !in_array($d, $canAct, true)) fail('Nicht erlaubt.', 403);
    $seats = (int)($in['seats'] ?? 0); if ($seats < 1 || $seats > 8) fail('Bitte 1 bis 8 freie Plätze angeben.');
    if (count($s['rides']) > 2000) fail('Zu viele Fahrten gespeichert.');
    $id = newId();
    $s['rides'][$id] = ['id' => $id, 'eventId' => $ev, 'driverId' => $d, 'seats' => $seats, 'from' => str($in['from'] ?? '', 60),
      'time' => preg_match('/^\d{2}:\d{2}$/', (string)($in['time'] ?? '')) ? $in['time'] : '', 'note' => str($in['note'] ?? '', 120), 'riders' => []];
    break;
  case 'joinRide': case 'leaveRide':
    $r = $in['rideId'] ?? null; $m = $in['memberId'] ?? null;
    if (!validId($r) || !isset($s['rides'][$r])) fail('Diese Fahrt gibt es nicht mehr.');
    if (!validId($m) || !in_array($m, $canAct, true)) fail('Du kannst nur dich oder deine Kinder eintragen.', 403);
    $riders = $s['rides'][$r]['riders'] ?? [];
    if ($action === 'joinRide') {
      if (in_array($m, $riders, true)) break;
      if ($m === $s['rides'][$r]['driverId']) fail('Du fährst diese Fahrt selbst.');
      if (count($riders) >= $s['rides'][$r]['seats']) fail('Diese Fahrt ist leider schon voll.');
      foreach ($s['rides'] as $k => $x) if ($x['eventId'] === $s['rides'][$r]['eventId'] && $k !== $r) $s['rides'][$k]['riders'] = array_values(array_diff($x['riders'] ?? [], [$m]));
      $riders[] = $m;
    } else $riders = array_values(array_diff($riders, [$m]));
    $s['rides'][$r]['riders'] = $riders;
    break;
  case 'deleteRide':
    $r = $in['rideId'] ?? null; if (!validId($r) || !isset($s['rides'][$r])) break;
    if (!in_array($s['rides'][$r]['driverId'], $canAct, true) && !in_array('termine', $perms, true)) fail('Nicht erlaubt.', 403);
    unset($s['rides'][$r]);
    break;
  // ---- Bring- und Helferlisten: Einträge mit benötigter Anzahl, man trägt sich selbst ein und aus ----
  case 'addBring':
    $ev = $in['eventId'] ?? null; if (!validId($ev) || !isset($s['events'][$ev])) fail('Diesen Termin gibt es nicht mehr.');
    if (!$me && !in_array('termine', $perms, true)) fail('Nicht erlaubt.', 403);
    $text = str($in['text'] ?? '', 60); if ($text === '') fail('Bitte eintragen, was gebraucht wird.');
    $kind = ($in['kind'] ?? '') === 'help' ? 'help' : 'bring';
    $qty = max(1, min(20, (int)($in['qty'] ?? 1)));
    $n = 0; foreach ($s['bring'] as $b) if ($b['eventId'] === $ev) $n++; if ($n >= 40) fail('Die Liste ist voll.');
    $id = newId(); $s['bring'][$id] = ['id' => $id, 'eventId' => $ev, 'kind' => $kind, 'text' => $text, 'qty' => $qty, 'by' => $me[0] ?? null, 'takers' => []];
    break;
  case 'takeBring': case 'dropBring':
    $b = $in['id'] ?? null; $m = $in['memberId'] ?? null;
    if (!validId($b) || !isset($s['bring'][$b])) fail('Diesen Eintrag gibt es nicht mehr.');
    if (!validId($m) || (!in_array($m, $canAct, true) && !($action === 'dropBring' && in_array('termine', $perms, true)))) fail('Du kannst nur dich oder deine Kinder eintragen.', 403);
    $t = $s['bring'][$b]['takers'] ?? [];
    if ($action === 'takeBring') {
      if (in_array($m, $t, true)) break;
      if (count($t) >= ($s['bring'][$b]['qty'] ?? 1)) fail('Hier sind schon genug eingetragen.');
      $t[] = $m;
    } else $t = array_values(array_diff($t, [$m]));
    $s['bring'][$b]['takers'] = $t;
    break;
  case 'deleteBring':
    $b = $in['id'] ?? null; if (!validId($b) || !isset($s['bring'][$b])) break;
    if (!in_array($s['bring'][$b]['by'] ?? '', $me, true) && !in_array('termine', $perms, true)) fail('Nicht erlaubt.', 403);
    unset($s['bring'][$b]);
    break;
  // ---- Material mitnehmen und zurückbringen (Eltern für ihre Kinder; Verwaltung über inventory-api.php) ----
  case 'invCheckout': case 'invReturn':
    $iid = $in['id'] ?? null; if (!validId($iid) || !isset($s['inventory'][$iid])) fail('Diesen Gegenstand gibt es nicht mehr.');
    $it = $s['inventory'][$iid];
    if (!in_array($it['assignedMemberId'] ?? null, $canAct, true)) fail('Nur für Material, das dir oder deinem Kind zugeordnet ist.', 403);
    if ($action === 'invCheckout') {
      if (!empty($it['checkout'])) fail('Dieses Material ist schon als mitgenommen eingetragen.');
      $s['inventory'][$iid]['checkout'] = ['memberId' => $it['assignedMemberId'], 'name' => '', 'by' => $me[0] ?? null, 'at' => time(), 'from' => $it['location'] ?? 'Turnhalle'];
      $s['inventory'][$iid]['location'] = 'mitgenommen';
    } else {
      if (empty($it['checkout'])) break;
      $s['inventory'][$iid]['location'] = $it['checkout']['from'] ?? 'Turnhalle';
      $s['inventory'][$iid]['checkout'] = null;
    }
    // Änderungsprotokoll wie in inventory-api.php (180 Tage, höchstens 2000 Einträge)
    $s['inventoryLog'][] = ['at' => time(), 'by' => $me[0] ?? null, 'act' => $action === 'invCheckout' ? 'checkout' : 'return', 'item' => $iid, 'nr' => $it['inventoryNumber'] ?? '', 'note' => 'über die Mitglieder-App'];
    $s['inventoryLog'] = array_slice(array_values(array_filter($s['inventoryLog'], fn($e) => $e['at'] >= time() - 180 * 86400)), -2000);
    break;
  case 'mergeDuplicates':
    // Gleiche Termine (Datum, Beginn, Art, Mannschaften) zu einem zusammenführen. Antworten, Fahrten und Mitbringlisten wandern mit.
    $groups = [];
    foreach ($s['events'] as $e) { $tm = $e['teams'] ?? []; sort($tm);
      $groups[$e['date'] . '|' . ($e['time'] ?? '') . '|' . ($e['type'] ?? '') . '|' . implode(',', $tm)][] = $e['id']; }
    $score = function ($id) use ($s) { $e = $s['events'][$id]; $p = 0;
      foreach (['meet', 'end', 'title', 'place', 'note'] as $k) if (($e[$k] ?? '') !== '') $p += 10;
      foreach ($s['answers'] as $a) if ($a['eventId'] === $id && ($a['status'] ?? '') !== '') $p++;
      return $p; };
    $merged = 0; $list = [];
    foreach ($groups as $ids) { if (count($ids) < 2) continue;
      usort($ids, fn($a, $b) => $score($b) <=> $score($a)); $keep = array_shift($ids); $ke = $s['events'][$keep];
      $list[] = ['date' => $ke['date'], 'time' => $ke['time'] ?? '', 'title' => $ke['title'] ?: $ke['type'], 'n' => count($ids)];
      if (empty($in['apply'])) { $merged += count($ids); continue; }
      foreach ($ids as $dup) { $de = $s['events'][$dup];
        foreach (['meet', 'end', 'title', 'place', 'note'] as $k) if (($ke[$k] ?? '') === '' && ($de[$k] ?? '') !== '') $ke[$k] = $de[$k];
        foreach ($s['answers'] as $k => $a) if ($a['eventId'] === $dup) {
          $nk = $keep . '_' . $a['memberId']; $cur = $s['answers'][$nk] ?? null;
          if (!$cur || ($cur['status'] ?? '') === '' || ($a['at'] ?? 0) > ($cur['at'] ?? 0)) { $a['eventId'] = $keep; $s['answers'][$nk] = $a; }
          unset($s['answers'][$k]); }
        foreach (['rides', 'bring'] as $sec) foreach ($s[$sec] as $k => $x) if ($x['eventId'] === $dup) $s[$sec][$k]['eventId'] = $keep;
        unset($s['events'][$dup]); $merged++; }
      $s['events'][$keep] = $ke; }
    $result['merged'] = $merged; $result['groups'] = $list;
    if (empty($in['apply'])) { flock($lock, LOCK_UN); out($result); }
    break;
  case 'restoreMerge':
    // Daten aus einer Sicherung ergänzen: Nur was es im aktuellen Stand nicht gibt, wird übernommen. Nichts wird überschrieben.
    $b = $in['backup'] ?? null;
    if (!is_array($b) || !isset($b['members']) || !is_array($b['members'])) fail('Das ist keine gültige Sicherung der Teamkabine.');
    foreach (['teams', 'events', 'members', 'answers', 'invites', 'rides', 'bring', 'inventory'] as $k) $b[$k] = is_array($b[$k] ?? null) ? $b[$k] : [];
    $b['schema'] = (int)($b['schema'] ?? 1); $b = migrate($b);
    $t = $s; $t['inventory'] = is_array($t['inventory'] ?? null) ? $t['inventory'] : [];
    $n = ['teams' => 0, 'members' => 0, 'events' => 0, 'answers' => 0, 'rides' => 0, 'bring' => 0, 'inventory' => 0];
    $ok = fn($x) => is_array($x) && validId($x['id'] ?? null);
    // Mannschaften: gleiche Namen werden zusammengeführt, Verweise in Mitgliedern und Terminen umgeschrieben.
    $byName = []; foreach ($t['teams'] as $x) $byName[mb_strtolower($x['name'] ?? '')] = $x['id'];
    $tmap = [];
    foreach ($b['teams'] as $x) { if (!$ok($x)) continue; $k = mb_strtolower($x['name'] ?? '');
      if (isset($t['teams'][$x['id']])) $tmap[$x['id']] = $x['id'];
      elseif (isset($byName[$k])) $tmap[$x['id']] = $byName[$k];
      else { $t['teams'][$x['id']] = $x; $byName[$k] = $x['id']; $tmap[$x['id']] = $x['id']; $n['teams']++; } }
    $remap = fn($ids) => array_values(array_unique(array_filter(array_map(fn($i) => $tmap[$i] ?? null, is_array($ids) ? $ids : []))));
    $hashes = array_map(fn($m) => $m['tokenHash'] ?? '', $t['members']);
    foreach ($b['members'] as $x) if ($ok($x) && !isset($t['members'][$x['id']]) && !in_array($x['tokenHash'] ?? '', $hashes, true)) {
      $users = array_map(fn($m) => mb_strtolower($m['login']['user'] ?? ''), $t['members']);
      if (isset($x['login']) && in_array(mb_strtolower($x['login']['user'] ?? ''), $users, true)) unset($x['login']); // Benutzername schon vergeben
      $x['teams'] = $remap($x['teams'] ?? []); $x['coach'] = $remap($x['coach'] ?? []);
      $t['members'][$x['id']] = $x; $n['members']++;
    }
    $evKey = function ($e) { $tm = $e['teams'] ?? []; sort($tm); return $e['date'] . '|' . ($e['time'] ?? '') . '|' . ($e['type'] ?? '') . '|' . implode(',', $tm); };
    $evKeys = []; foreach ($t['events'] as $e) $evKeys[$evKey($e)] = $e['id'];
    $evMap = [];
    foreach ($b['events'] as $x) if ($ok($x) && !isset($t['events'][$x['id']]) && validDate($x['date'] ?? null)) { $x['teams'] = $remap($x['teams'] ?? []);
      $k = $evKey($x); if (isset($evKeys[$k])) { $evMap[$x['id']] = $evKeys[$k]; continue; } // gleicher Termin schon vorhanden: Antworten dorthin
      $t['events'][$x['id']] = $x; $evKeys[$k] = $x['id']; $n['events']++; }
    foreach ($b['answers'] as $x) { if (!is_array($x)) continue; $x['eventId'] = $evMap[$x['eventId'] ?? ''] ?? ($x['eventId'] ?? ''); $k = $x['eventId'] . '_' . ($x['memberId'] ?? '');
      if (!isset($t['answers'][$k]) && isset($t['events'][$x['eventId']], $t['members'][$x['memberId'] ?? ''])) { $t['answers'][$k] = $x; $n['answers']++; } }
    foreach (['rides', 'bring'] as $sec) foreach ($b[$sec] as $x) if ($ok($x) && !isset($t[$sec][$x['id']]) && isset($t['events'][$x['eventId'] = $evMap[$x['eventId'] ?? ''] ?? ($x['eventId'] ?? '')])) { $t[$sec][$x['id']] = $x; $n[$sec]++; }
    $nums = array_map(fn($x) => mb_strtolower($x['inventoryNumber'] ?? ''), $t['inventory']);
    foreach ($b['inventory'] as $x) if ($ok($x) && !isset($t['inventory'][$x['id']]) && !in_array(mb_strtolower($x['inventoryNumber'] ?? ''), $nums, true)) {
      if (($x['assignedMemberId'] ?? null) !== null && !isset($t['members'][$x['assignedMemberId']])) $x['assignedMemberId'] = null;
      $t['inventory'][$x['id']] = $x; $nums[] = mb_strtolower($x['inventoryNumber'] ?? ''); $n['inventory']++;
    }
    $result['added'] = $n;
    if (empty($in['apply'])) { flock($lock, LOCK_UN); out($result); }
    if (array_sum($n) > 0) {
      $backup = __DIR__ . '/daten/sicherung-vor-wiederherstellung-' . date('Y-m-d-His') . '.php';
      if (is_file(STORE) && !copy(STORE, $backup)) fail('Sicherungskopie konnte nicht angelegt werden. Es wurde nichts verändert.', 500);
      $s = $t;
    }
    break;
  // ---- Erinnerungen per Push-Mitteilung ----
  case 'pushSubscribe':
    // Gerät meldet sich für Erinnerungen an. Gespeichert werden nur die technische Geräteadresse und die IDs der eigenen Profile/Kinder.
    $sub = $in['sub'] ?? null; if (!validPushSub($sub)) fail('Ungültige Anmeldung für Mitteilungen.');
    if (!$canAct) fail('Nicht angemeldet.', 401);
    $origin = 'https://' . preg_replace('/[^a-z0-9.\-:]/i', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    pushWith(function (&$d) use ($sub, $canAct, $origin) { $d['subs'][hash('sha256', $sub['endpoint'])] = ['endpoint' => $sub['endpoint'], 'p256dh' => $sub['p256dh'], 'auth' => $sub['auth'], 'members' => $canAct, 'origin' => $origin, 'updated' => time()]; if (count($d['subs']) > 1000) array_shift($d['subs']); return true; });
    break;
  case 'setRemindEmail':
    // Freiwillig: E-Mail-Adresse für Erinnerungen. Nur für eigene Profile, leer = löschen.
    $id = $in['memberId'] ?? null; if (!validId($id) || !in_array($id, array_filter(mineMap($s, $tokens)), true)) fail('Nicht erlaubt.', 403);
    $mail = trim((string)($in['email'] ?? ''));
    if ($mail === '') unset($s['members'][$id]['remindEmail']);
    elseif (mb_strlen($mail) > 120 || !filter_var($mail, FILTER_VALIDATE_EMAIL)) fail('Diese E-Mail-Adresse sieht nicht richtig aus.');
    else $s['members'][$id]['remindEmail'] = $mail;
    break;
  case 'mailTest':
    // Test-E-Mail nur an die eigene gespeicherte Adresse, höchstens alle 10 Minuten.
    $id = $in['memberId'] ?? null; if (!validId($id) || !in_array($id, array_filter(mineMap($s, $tokens)), true)) fail('Nicht erlaubt.', 403);
    $to = (string)($s['members'][$id]['remindEmail'] ?? ''); if ($to === '') fail('Bitte zuerst deine E-Mail-Adresse speichern.');
    $from = (string)($ERINNERUNG_ABSENDER ?? ''); if ($from === '') fail('Der Versand per E-Mail ist auf dem Server noch nicht eingerichtet.');
    if (($s['members'][$id]['mailTestAt'] ?? 0) > time() - 600) fail('Eine Test-E-Mail ist schon unterwegs. Bitte in ein paar Minuten noch einmal.', 429);
    $s['members'][$id]['mailTestAt'] = time();
    $fn = explode(' ', trim($s['members'][$id]['name']))[0];
    if (!reminderMail($from, $to, "Hallo $fn,\n\nso sieht deine Erinnerung aus: Fehlt am Tag vor einem Termin um 10 Uhr noch eine Antwort, bekommst du eine E-Mail wie diese.\n\nAbschalten kannst du sie in der Teamkabine unter „Mein Profil“, indem du deine E-Mail-Adresse löschst.\n")) fail('Die E-Mail konnte nicht verschickt werden. Bitte die Absender-Adresse in config.php prüfen.', 502);
    break;
  case 'pushUnsubscribe':
    $ep = (string)($in['endpoint'] ?? '');
    pushWith(function (&$d) use ($ep) { unset($d['subs'][hash('sha256', $ep)]); return true; });
    break;
  case 'pushTest':
    $ep = (string)($in['endpoint'] ?? ''); $code = 0;
    pushWith(function (&$d) use ($ep, $canAct, &$code, $s) {
      $x = $d['subs'][hash('sha256', $ep)] ?? null; if (!$x || !array_intersect($x['members'], $canAct)) return false;
      $code = pushSend($d['vapid'], $x, ['title' => 'Teamkabine', 'body' => 'So sieht deine Erinnerung aus. Am Tag vor einem Termin um 10 Uhr, wenn noch eine Antwort fehlt.', 'url' => './'], ((string)($GLOBALS['ERINNERUNG_KONTAKT'] ?? '') ?: $x['origin']));
      if ($code === 404 || $code === 410) { unset($d['subs'][hash('sha256', $ep)]); return true; } return false; });
    if ($code < 200 || $code >= 300) fail('Die Test-Mitteilung kam nicht an (' . $code . '). Bitte Erinnerung aus- und wieder einschalten.', 502);
    break;
  default:
    fail('Unbekannte Aktion.');
}
save($s);
flock($lock, LOCK_UN);
out($result);
