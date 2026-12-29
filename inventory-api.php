<?php
/** BinDabei inventory API, first implementation slice of issue #1.
 * Uses the existing data file and lock. No changes to existing API required.
 * Access: board code or an admin session (username + password) of a member with role 'vorstand' or 'material'.
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function errorReply(string $message, int $code = 400): void { reply(['fehler' => $message], $code); }
function cleanText($value, int $limit): string {
    return mb_substr(trim(is_string($value) ? $value : ''), 0, $limit);
}
// Rückgabedatum: echtes Kalenderdatum, sonst leer.
function validDue($v): string { return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : ''; }
// Änderungsprotokoll: wer, wann, was, welcher Gegenstand. Sparsam: höchstens 180 Tage und 2000 Einträge.
function invLog(array &$state, string $act, ?string $id, string $note = ''): void {
    global $WHO;
    $it = $id ? ($state['inventory'][$id] ?? []) : [];
    $state['inventoryLog'][] = ['at' => time(), 'by' => $WHO, 'act' => $act, 'item' => $id, 'nr' => $it['inventoryNumber'] ?? '', 'note' => mb_substr($note, 0, 120)];
    $cut = time() - 180 * 86400;
    $state['inventoryLog'] = array_slice(array_values(array_filter($state['inventoryLog'], fn($e) => $e['at'] >= $cut)), -2000);
}
function idOk($value): bool { return is_string($value) && preg_match('/^[a-f0-9]{16}$/D', $value) === 1; }

$config = __DIR__ . '/config.php';
if (!is_file($config)) errorReply('Konfiguration fehlt.', 503);
require $config;
require __DIR__ . '/sperre.php';
$secret = (string)($VORSTANDSCODE ?? '');
if (strlen($secret) < 8 || $secret === 'bitte-aendern') errorReply('Notfallcode nicht konfiguriert.', 503);
const INVENTORY_STORE = __DIR__ . '/daten/speicher.php';
const INVENTORY_LOCK = __DIR__ . '/daten/speicher.lock';
const INVENTORY_GUARD = "<?php exit; ?>\n";
const INVENTORY_ROLES = ['vorstand', 'material']; // Rollen aus api.php, die das Inventar verwalten dürfen

function readStore(): array {
    if (!is_file(INVENTORY_STORE)) errorReply('Datenspeicher noch nicht eingerichtet.', 503);
    $raw = file_get_contents(INVENTORY_STORE);
    if ($raw === false || !str_starts_with($raw, INVENTORY_GUARD)) errorReply('Datenspeicher beschädigt.', 500);
    $state = json_decode(substr($raw, strlen(INVENTORY_GUARD)), true);
    if (!is_array($state)) errorReply('Datenspeicher beschädigt.', 500);
    $state['inventory'] ??= [];
    if (!is_array($state['inventory'])) errorReply('Inventardaten beschädigt.', 500);
    return $state;
}
function writeStore(array $state): void {
    $encoded = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $tmp = INVENTORY_STORE . '.' . bin2hex(random_bytes(8)) . '.tmp';
    if (file_put_contents($tmp, INVENTORY_GUARD . $encoded) === false || !rename($tmp, INVENTORY_STORE)) {
        @unlink($tmp);
        errorReply('Speichern fehlgeschlagen.', 500);
    }
}
function normalizeItem(array $input, array $state, ?array $existing = null): array {
    $number = cleanText($input['inventoryNumber'] ?? ($existing['inventoryNumber'] ?? ''), 40);
    $name = cleanText($input['name'] ?? ($existing['name'] ?? ''), 100);
    if ($number === '' || $name === '') errorReply('Inventarnummer und Bezeichnung sind erforderlich.');
    foreach ($state['inventory'] as $other) {
        if (($other['id'] ?? null) !== ($existing['id'] ?? null) && mb_strtolower($other['inventoryNumber'] ?? '') === mb_strtolower($number)) {
            errorReply('Inventarnummer bereits vergeben.', 409);
        }
    }
    // Ausdrücklich null/leer gesendet = Zuordnung aufheben; Feld fehlt = bisherige Zuordnung behalten.
    $assigned = array_key_exists('assignedMemberId', $input) ? $input['assignedMemberId'] : ($existing['assignedMemberId'] ?? null);
    if ($assigned === '') $assigned = null;
    if ($assigned !== null && (!idOk($assigned) || !isset($state['members'][$assigned]))) errorReply('Unbekanntes Mitglied.');
    $condition = $input['condition'] ?? ($existing['condition'] ?? 'gut');
    if (!in_array($condition, ['neu', 'gut', 'gebraucht', 'defekt'], true)) errorReply('Ungültiger Zustand.');
    return [
        'id' => $existing['id'] ?? bin2hex(random_bytes(8)),
        'inventoryNumber' => $number,
        'category' => cleanText($input['category'] ?? ($existing['category'] ?? 'Rollschuhe'), 50),
        'name' => $name,
        'size' => cleanText($input['size'] ?? ($existing['size'] ?? ''), 20),
        'color' => cleanText($input['color'] ?? ($existing['color'] ?? ''), 40),
        // Name des Kindes als Text, solange es nicht in der App angemeldet ist (nur für Verwaltung sichtbar)
        'assignedName' => cleanText($input['assignedName'] ?? ($existing['assignedName'] ?? ''), 60),
        'condition' => $condition,
        'assignedMemberId' => $assigned,
        'location' => cleanText($input['location'] ?? ($existing['location'] ?? 'Turnhalle'), 40) ?: 'Turnhalle',
        'notes' => cleanText($input['notes'] ?? ($existing['notes'] ?? ''), 300),
        'retired' => $existing['retired'] ?? false,
        'checkout' => $existing['checkout'] ?? null,
    ];
}

// Zugriff: Vorstandscode (Notfallzugang) oder Verwaltungs-Sitzung (admin-Anmeldung) eines Mitglieds mit Rolle Vorstand oder Material.
$WHO = null; // wer ändert (für das Änderungsprotokoll): Mitglieds-ID oder 'notfall'
function inventoryAllowed(string $secret): bool {
    global $WHO;
    $provided = (string)($_SERVER['HTTP_X_VORSTANDSCODE'] ?? '');
    // Gemeinsame Versuchssperre mit api.php (sperre.php)
    if ($provided !== '' && ($rest = sperreRest($secret)) > 0) errorReply(sperreMeldung($rest), 429);
    if ($provided !== '' && hash_equals($secret, $provided)) { $WHO = 'notfall'; return true; }
    if ($provided !== '') sperreFehler($secret);
    $sess = (string)($_SERVER['HTTP_X_SITZUNG'] ?? '');
    if (preg_match('/^[a-f0-9]{64}$/D', $sess) !== 1) $sess = '';
    if ($sess === '' || !is_file(INVENTORY_STORE)) return false;
    $state = json_decode(substr((string)file_get_contents(INVENTORY_STORE), strlen(INVENTORY_GUARD)), true);
    if (!is_array($state)) return false;
    // Verwaltungs-Sitzung aus admin.html
    $x = $state['sessions'][hash('sha256', 'rhf|' . $sess)] ?? null;
    if (!$x || ($x['expires'] ?? 0) <= time()) return false;
    if (!empty($x['notfall'])) { $WHO = 'notfall'; return true; } // befristete Notfall-Sitzung
    if (array_intersect($state['members'][$x['memberId'] ?? '']['roles'] ?? [], INVENTORY_ROLES)) { $WHO = $x['memberId']; return true; }
    return false;
}
if (!inventoryAllowed($secret)) { usleep(800000); errorReply('Nicht berechtigt.', 403); }

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
    $state = readStore();
    $log = array_slice(array_reverse($state['inventoryLog'] ?? []), 0, 100);
    reply(['inventory' => array_values($state['inventory']), 'log' => $log]);
}
if ($method !== 'POST') errorReply('Methode nicht erlaubt.', 405);
// Anfragegröße begrenzen (z. B. CSV-Import): höchstens 512 KB.
$rawIn = (string)file_get_contents('php://input', false, null, 0, 512 * 1024 + 1);
if (strlen($rawIn) > 512 * 1024) errorReply('Die Anfrage ist zu groß. Bitte die Liste in kleineren Teilen importieren.', 413);
@set_time_limit(20);
$input = json_decode($rawIn, true);
if (!is_array($input)) errorReply('Ungültige JSON-Anfrage.');
$action = $input['action'] ?? '';
if (!in_array($action, ['create', 'update', 'retire', 'restore', 'import', 'checkout', 'return'], true)) errorReply('Unbekannte Aktion.');
$lock = fopen(INVENTORY_LOCK, 'c');
if (!$lock || !flock($lock, LOCK_EX)) errorReply('Datenspeicher belegt.', 503);
$state = readStore();
if ($action === 'import') {
    // Liste (z. B. aus CSV) in einem Schritt übernehmen. Vorhandene Inventarnummern werden übersprungen, nichts wird überschrieben.
    $rows = is_array($input['items'] ?? null) ? array_slice($input['items'], 0, 500) : [];
    $created = 0; $updated = 0; $skipped = []; $errors = [];
    $byNr = []; foreach ($state['inventory'] as $o) $byNr[mb_strtolower($o['inventoryNumber'] ?? '')] = $o['id']; // einmal aufbauen statt je Zeile suchen
    foreach ($rows as $n => $row) {
        if (!is_array($row)) continue;
        $nr = mb_strtolower(cleanText($row['inventoryNumber'] ?? '', 40));
        $dupId = $byNr[$nr] ?? null;
        if ($dupId !== null) {
            // Vorhandener Gegenstand: nur leere Felder ergänzen, nichts überschreiben.
            $o = $state['inventory'][$dupId]; $chg = false;
            $color = cleanText($row['color'] ?? '', 40); $model = cleanText($row['name'] ?? '', 100); $an = cleanText($row['assignedName'] ?? '', 60);
            if ($color !== '' && ($o['color'] ?? '') === '') {
                $o['color'] = $color; $chg = true;
                if ($model !== '' && ($o['name'] ?? '') === $model . ', ' . $color) $o['name'] = $model; // altes Format "Modell, Farbe" aufteilen
            }
            if ($an !== '' && ($o['assignedName'] ?? '') === '' && empty($o['assignedMemberId'])) { $o['assignedName'] = $an; $chg = true; }
            if ($chg) { $state['inventory'][$dupId] = $o; $updated++; } else $skipped[] = cleanText($row['inventoryNumber'] ?? '', 40);
            continue;
        }
        unset($row['assignedMemberId']); // Zuordnungen nur einzeln in der App
        $name = cleanText($row['name'] ?? '', 100); $cond = $row['condition'] ?? 'gut';
        if ($nr === '' || $name === '' || !in_array($cond, ['neu', 'gut', 'gebraucht', 'defekt'], true)) { $errors[] = 'Zeile ' . ($n + 1); continue; }
        $item = normalizeItem($row, $state);
        $state['inventory'][$item['id']] = $item; $byNr[$nr] = $item['id']; $created++;
    }
    invLog($state, 'import', null, "$created neu, $updated ergänzt");
    try { writeStore($state); } catch (JsonException $e) { errorReply('Inventardaten konnten nicht kodiert werden.', 500); }
    flock($lock, LOCK_UN); fclose($lock);
    reply(['ok' => true, 'created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'errors' => $errors]);
}
if ($action === 'create') {
    $item = normalizeItem($input, $state);
    $state['inventory'][$item['id']] = $item;
    invLog($state, 'create', $item['id']);
} else {
    $id = $input['id'] ?? null;
    if (!idOk($id) || !isset($state['inventory'][$id])) errorReply('Gegenstand nicht gefunden.', 404);
    if ($action === 'retire') {
        $state['inventory'][$id]['retired'] = true; invLog($state, 'retire', $id);
    } elseif ($action === 'checkout') {
        // Mitnahme: für welches Kind (Mitglied oder Name). Warnung, wenn das Material jemand anderem zugeordnet ist.
        $it = $state['inventory'][$id];
        if (!empty($it['checkout'])) errorReply('Dieses Material ist schon als mitgenommen eingetragen.', 409);
        $mid = $input['memberId'] ?? null; if ($mid === '') $mid = null;
        if ($mid !== null && (!idOk($mid) || !isset($state['members'][$mid]))) errorReply('Unbekanntes Mitglied.');
        $nm = cleanText($input['name'] ?? '', 60);
        if ($mid === null && $nm === '') errorReply('Bitte angeben, für wen das Material mitgenommen wird.');
        $owner = $it['assignedMemberId'] ?? null; $ownerName = $owner ? ($state['members'][$owner]['name'] ?? '') : ($it['assignedName'] ?? '');
        $same = $owner ? $owner === $mid : ($ownerName === '' || mb_strtolower($ownerName) === mb_strtolower($nm));
        if (!$same && empty($input['confirm'])) {
            $for = $mid ? ($state['members'][$mid]['name'] ?? '') : $nm;
            reply(['warn' => "Dieses Material ist {$ownerName} zugeordnet. Du möchtest es für {$for} mitnehmen. Bitte prüfe, ob das abgesprochen ist."], 409);
        }
        $state['inventory'][$id]['checkout'] = ['memberId' => $mid, 'name' => $mid ? '' : $nm, 'by' => null, 'at' => time(), 'from' => $it['location'] ?? 'Turnhalle', 'due' => validDue($input['due'] ?? '')];
        invLog($state, 'checkout', $id, ($mid ? ($state['members'][$mid]['name'] ?? '') : $nm) . (!$same ? ' (trotz Zuordnung zu ' . $ownerName . ' bestätigt)' : ''));
        $state['inventory'][$id]['location'] = 'mitgenommen';
    } elseif ($action === 'return') {
        $it = $state['inventory'][$id];
        if (!empty($it['checkout'])) { $state['inventory'][$id]['location'] = $it['checkout']['from'] ?? 'Turnhalle'; $state['inventory'][$id]['checkout'] = null; invLog($state, 'return', $id); }
    } elseif ($action === 'restore') {
        $state['inventory'][$id]['retired'] = false; invLog($state, 'restore', $id);
    } else {
        $before = $state['inventory'][$id];
        $state['inventory'][$id] = normalizeItem($input, $state, $before);
        $chg = array_keys(array_filter(['Zuordnung' => ($before['assignedMemberId'] ?? null) !== ($state['inventory'][$id]['assignedMemberId'] ?? null) || ($before['assignedName'] ?? '') !== ($state['inventory'][$id]['assignedName'] ?? ''),
            'Zustand' => ($before['condition'] ?? '') !== ($state['inventory'][$id]['condition'] ?? ''), 'Ort' => ($before['location'] ?? '') !== ($state['inventory'][$id]['location'] ?? '')]));
        invLog($state, 'update', $id, implode(', ', $chg));
    }
    $item = $state['inventory'][$id];
}
try { writeStore($state); }
catch (JsonException $e) { errorReply('Inventardaten konnten nicht kodiert werden.', 500); }
flock($lock, LOCK_UN);
fclose($lock);
reply(['ok' => true, 'item' => $item]);
