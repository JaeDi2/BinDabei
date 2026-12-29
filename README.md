# Teamkabine

**Teamkabine** ist eine sehr schlanke Web-App für Zu- und Absagen im Vereinssport. Trainer und Abteilungsleitung tragen Trainings, Spiele und Turniere ein, und die Spielerinnen und Spieler sagen mit einem Fingertipp zu, ab oder „vielleicht“. So sieht jeder auf einen Blick, wer zum nächsten Termin kommt.

**Schlank, schnell eingerichtet, ohne Werbung.** Die Teamkabine besteht aus einer Handvoll Dateien, braucht keine Datenbank und kein Konto bei einem Anbieter und ist in etwa zehn Minuten auf dem Webspace des Vereins eingerichtet. Es gibt keine Werbung, keine Abo-Kosten und keine Datensammelei. Im Mittelpunkt steht eine Frage: Wer kommt? Drumherum gibt es, was ein kleiner Verein im Alltag braucht: Fahrgemeinschaften, Mitbring- und Helferlisten und die Verwaltung des Vereinsmaterials.

Der Bereich für Zu- und Absagen heißt „Bin dabei“, daher auch der Name dieses Repositorys. Entstanden ist die App für die Rollhockey-Abteilung in Falkensee. Sie ist aber für jede Sportart und jeden Verein gedacht, ob Fußball, Handball, Volleyball oder Schwimmen.

## Was die App kann

- **Termine** für Training, Spiel, Turnier und Sonstiges, mit Datum, Uhrzeit, Ort und Hinweis. Trainings lassen sich wöchentlich wiederholen.
- **Zusage, Absage oder Vielleicht** mit optionalem Kommentar („komme später“). Eltern antworten für jedes Kind in einer eigenen Zeile. Jeder Termin zeigt, wer zugesagt hat, wer abgesagt hat und wer noch nicht geantwortet hat.
- **Fahrgemeinschaften:** Bei Spielen und Turnieren bietet man freie Plätze an (Abfahrtsort, Uhrzeit), andere tragen sich oder ihr Kind mit einem Tipp ein.
- **Mitbringen und Helfen:** Zu jedem Termin Listen wie „Kuchen (3)“ oder „Kasse (2 Helfer)“, in die man sich ein- und austrägt.
- **Kalender:** Einzelne Termine oder alle kommenden als Kalenderdatei (.ics) fürs Handy.
- **Für Trainer:** Termine ändern oder als „fällt aus“ markieren, eine fertige Erinnerung mit allen Offenen für die Messenger-Gruppe kopieren und die Beteiligung der letzten acht Wochen sehen.
- **Mannschaften:** Die Abteilungsleitung legt Mannschaften an. Spieler können mehreren Mannschaften angehören, und Termine gelten für eine, mehrere oder alle Mannschaften.
- **Rollen:** Abteilungsleitung (alles), Trainer (Termine und Einladungen) und Materialverantwortliche. Die Leitung vergibt die Rollen in der App.
- **Material:** Vereinsmaterial wie Rollschuhe erfassen, Kindern fest zuordnen und nach Größe, Zuordnung, Standort und Zustand filtern. Eltern sehen das Material ihres Kindes und melden selbst, wenn sie es mit nach Hause nehmen oder zurückbringen. Wer fremdes Material ausgibt, bekommt eine Warnung.
- **Eigene Verwaltungs-Anmeldung:** Wer eine Rolle hat, legt sich selbst Benutzername und Passwort an und verwaltet auf `admin.html`. Mitglieder-Zugänge haben keine Verwaltungsrechte, Passwörter werden nur als Hash gespeichert, nach Fehlversuchen wird gesperrt.
- **Für Eltern:** Eltern melden ihre Kinder an oder verknüpfen ein vorhandenes Kinderprofil und sagen dann für ihre Kinder zu oder ab. Eltern, Fahrer und Betreuer können ein Profil haben, ohne selbst mitzuspielen.
- **Fürs Handy gemacht:** Die App läuft im Browser, ohne Installation und ohne App-Store.

## Datenschutz von Anfang an

- **Keine Namenslisten durch die Abteilungsleitung:** Die Abteilungsleitung verteilt Einmal-Einladungscodes. Jedes Mitglied gibt seinen Namen und seine Mannschaften selbst ein.
- **Selbstbestimmt:** Jedes Mitglied kann seine Angaben jederzeit ändern oder sein Profil samt allen Antworten löschen.
- **Datensparsam:** Alte Termine werden nach einer einstellbaren Frist (Standard 365 Tage) automatisch mit allen Antworten gelöscht.
- **Auf dem eigenen Webspace:** Alle Daten bleiben beim Verein. Es gibt keine Cloud-Dienste, kein Tracking, keine Cookies und keine Google-Schriften.

## Technik in Kürze

- Läuft auf jedem gewöhnlichen Webspace mit PHP 7.4 oder neuer, etwa mit Plesk. Eine Datenbank ist nicht nötig.
- Die Daten liegen in `daten/speicher.php`, die Einstellungen in `config.php`. Beide sind nicht im Repository und werden bei Updates nie überschrieben.
- Ändert sich das Datenformat, wandelt die App die Daten beim Update automatisch um und legt vorher eine Sicherungskopie an.

Die Einrichtung ist Schritt für Schritt in [LIESMICH.txt](LIESMICH.txt) beschrieben.
