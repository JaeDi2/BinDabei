<?php
// Erinnerungen: schickt am Tag vor einem Termin ab 10 Uhr (deutsche Zeit) eine Push-Mitteilung an alle Geräte,
// deren Profile (oder Kinder) für diesen Termin noch nicht geantwortet haben. Läuft höchstens einmal pro Tag.
// Start per geplanter Aufgabe in Plesk, am besten stündlich (siehe LIESMICH.txt).
declare(strict_types=1);
$cli = PHP_SAPI === 'cli';
if (!$cli) header('Content-Type: text/plain; charset=utf-8');
if (!is_file(__DIR__ . '/config.php')) { echo "config.php fehlt\n"; exit(1); }
require __DIR__ . '/config.php';
require __DIR__ . '/push.php';
$ERINNERUNG_KONTAKT = (string)($ERINNERUNG_KONTAKT ?? '');
$ERINNERUNG_ABSENDER = (string)($ERINNERUNG_ABSENDER ?? '');
$key = (string)($ERINNERUNG_SCHLUESSEL ?? '');
if (!$cli && (strlen($key) < 16 || !hash_equals($key, (string)($_GET['schluessel'] ?? '')))) { http_response_code(403); echo "Nicht erlaubt.\n"; exit; }
$force = $cli ? in_array('--jetzt', $argv, true) : isset($_GET['jetzt']);

$tz = new DateTimeZone('Europe/Berlin'); $now = new DateTime('now', $tz);
$today = $now->format('Y-m-d'); $tomorrow = (clone $now)->modify('+1 day')->format('Y-m-d');
if (!$force && (int)$now->format('G') < 10) { echo "Noch nicht 10 Uhr.\n"; exit; }

$file = __DIR__ . '/daten/speicher.php';
$s = is_file($file) ? json_decode(substr((string)file_get_contents($file), strlen("<?php exit; ?>\n")), true) : null;
if (!is_array($s)) { echo "Keine Daten.\n"; exit; }
$members = $s['members'] ?? []; $answered = [];
foreach ($s['answers'] ?? [] as $a) $answered[$a['eventId'] . '|' . $a['memberId']] = true;
$events = array_values(array_filter($s['events'] ?? [], fn($e) => ($e['date'] ?? '') === $tomorrow && empty($e['cancelled'])));
usort($events, fn($a, $b) => strcmp(($a['meet'] ?? '') ?: ($a['time'] ?? ''), ($b['meet'] ?? '') ?: ($b['time'] ?? '')));
$teamName = fn($id) => $s['teams'][$id]['name'] ?? '';
$label = function ($e) use ($teamName) {
  $t = trim(($e['title'] ?? '') ?: ($e['type'] ?? 'Termin'));
  $tn = implode(', ', array_filter(array_map($teamName, $e['teams'] ?? [])));
  $time = ($e['meet'] ?? '') ? 'Treffen ' . $e['meet'] : (($e['time'] ?? '') ? $e['time'] . ' Uhr' : '');
  return $t . ($tn ? ' ' . $tn : '') . ($time ? ', ' . $time : '');
};
$first = fn($n) => explode(' ', trim((string)$n))[0];

// Welche Termine von morgen haben für diese Personen noch keine Antwort? Rückgabe: [[Termin, [Vornamen]], ...]
$linesFor = function (array $ids) use ($events, $members, $answered, $label, $first) {
  $lines = [];
  foreach ($events as $e) {
    $et = $e['teams'] ?? []; $who = [];
    foreach (array_unique($ids) as $mid) {
      $m = $members[$mid] ?? null;
      if (!$m || ($m['player'] ?? true) === false) continue;
      if ($et && !array_intersect($m['teams'] ?? [], $et)) continue;
      if (!isset($answered[$e['id'] . '|' . $mid])) $who[] = $first($m['name']);
    }
    if ($who) $lines[] = [$label($e), $who];
  }
  return $lines;
};
$names = fn($w) => count($w) > 1 ? implode(', ', array_slice($w, 0, -1)) . ' und ' . end($w) : $w[0];
$text = fn($lines) => count($lines) === 1
  ? 'Morgen: ' . $lines[0][0] . '. ' . $names($lines[0][1]) . (count($lines[0][1]) > 1 ? ' haben' : ' hat') . ' noch nicht zu- oder abgesagt.'
  : "Morgen fehlen noch Antworten:\n" . implode("\n", array_map(fn($l) => $l[0] . ': ' . $names($l[1]), $lines));

$sent = 0; $gone = 0; $mails = 0; $skip = ''; $origin = '';
pushWith(function (&$d) use (&$sent, &$gone, &$skip, &$origin, $force, $today, $linesFor, $text, $ERINNERUNG_KONTAKT) {
  if (!$force && $d['lastRun'] === $today) { $skip = "Heute schon erledigt.\n"; return false; }
  $d['lastRun'] = $today;
  foreach ($d['subs'] as $k => $x) {
    $origin = $origin ?: ($x['origin'] ?? '');
    $lines = $linesFor($x['members']);
    if (!$lines) continue;
    $code = pushSend($d['vapid'], $x, ['title' => 'Teamkabine: Bitte zu- oder absagen', 'body' => $text($lines), 'url' => './', 'tag' => 'erinnerung-' . $today], $ERINNERUNG_KONTAKT ?: $x['origin']);
    if ($code === 404 || $code === 410) { unset($d['subs'][$k]); $gone++; } elseif ($code >= 200 && $code < 300) $sent++;
  }
  return true;
});
// Freiwillige E-Mail-Erinnerung (Adresse trägt jedes Mitglied selbst ein)
$from = (string)($ERINNERUNG_ABSENDER ?? '');
if (!$skip && $from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) {
  $url = $origin ? $origin . '/' : '';
  foreach ($members as $m) {
    $to = (string)($m['remindEmail'] ?? ''); if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) continue;
    $ids = [$m['id']]; foreach ($members as $k) if (in_array($m['id'], $k['guardians'] ?? [], true)) $ids[] = $k['id'];
    $lines = $linesFor($ids); if (!$lines) continue;
    $body = "Hallo " . $first($m['name']) . ",\n\n" . $text($lines) . "\n\n" . ($url ? "Hier geht's zur Teamkabine: $url\n\n" : '') . "Diese Erinnerung kannst du in der Teamkabine unter „Mein Profil“ abschalten, indem du deine E-Mail-Adresse löschst.\n";
    $hdr = "From: Teamkabine <$from>\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    if (@mail($to, '=?UTF-8?B?' . base64_encode('Teamkabine: Bitte zu- oder absagen') . '?=', $body, $hdr)) $mails++;
  }
}
echo $skip ?: "Erinnerungen verschickt: $sent" . ($gone ? ", abgemeldete Geräte entfernt: $gone" : '') . ($mails ? ", E-Mails: $mails" : '') . "\n";
