<?php
// ===== Einstellungen der Teamkabine =====
// Name des Vereins oder der Abteilung, erscheint oben in der App.
$VEREINSNAME = 'Rollhockey Falkensee';

// Notfallcode (Variable $VORSTANDSCODE): Wer ihn kennt, kann Einladungscodes erzeugen, Termine anlegen
// und Mitglieder entfernen. Mindestens 8 Zeichen. Bitte unbedingt ändern!
$VORSTANDSCODE = 'bitte-aendern';

// Termine, die länger als so viele Tage vorbei sind, werden samt Antworten
// automatisch gelöscht (Datensparsamkeit). 0 = nie löschen.
$AUFBEWAHRUNG_TAGE = 365;

// So viele Tage ist ein Einladungscode gültig.
$EINLADUNG_GUELTIG_TAGE = 60;

// Erinnerungen (Push-Mitteilung am Tag vor einem Termin um 10 Uhr, wenn noch eine Antwort fehlt).
// Die geplante Aufgabe in Plesk startet erinnerung.php. Soll sie die Seite per URL abrufen statt das Skript
// direkt zu starten, hier einen langen Zufallsschlüssel eintragen und an die URL hängen: erinnerung.php?schluessel=...
$ERINNERUNG_SCHLUESSEL = '';
// Kontakt für die Mitteilungsdienste (Pflichtangabe, z. B. 'mailto:abteilung@example.org' oder die Adresse der App).
// Leer = Adresse der App.
$ERINNERUNG_KONTAKT = '';
// Absender für Erinnerungen per E-Mail (freiwillig, Mitglieder tragen ihre Adresse selbst ein).
// Am besten eine Adresse eurer eigenen Domain, z. B. 'teamkabine@rollhockey-falkensee.de'. Leer = keine E-Mails.
$ERINNERUNG_ABSENDER = '';
