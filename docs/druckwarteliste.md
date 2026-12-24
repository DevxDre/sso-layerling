# Druckwarteliste

Stand: 24.12.2026. Umgesetzt und lokal geprüft, noch nicht im Makerspace erprobt.
Entscheidungen zu Rechten und Daten: [ADR 0004](adr/0004-druckwarteliste.md).

## Einrichten

Die Seite `/druck.php` ist erst aktiv, wenn unter `/rechte.php` mindestens eine Regel
„Druckwarteliste betreuen“ etwas erlaubt. Eine weitere Konfiguration gibt es nicht.
Ohne eine solche Regel antwortet die Seite mit 404, und keine Datei ist gesperrt.

**Vor einer Rücksetzung auf ein Paket ohne Druckwarteliste alle Regeln „Druckwarteliste betreuen“
entfernen.** Ältere Pakete kennen diese Aktion nicht. Sie lehnen die gesamte Rechteliste ab, und
der Speicher antwortet dann allen Konten mit 503.

Einreichungen liegen als einzelne JSON-Dateien in `private/print-jobs/`, die Reihenfolge in
`order.json`. Das Verzeichnis gehört zu den Laufzeitdaten und in die Datensicherung.

## Rechte

| Aktion | Voraussetzung |
|---|---|
| Datei einreichen | eigenes Konto oder Bearbeitungsrecht für das Konto; mit dem Recht „Druckwarteliste betreuen“ genügt Leserecht |
| Stand und Kommentar sehen | eigene Datei oder selbst eingereicht |
| Tabelle sehen, ordnen, kommentieren, freigeben, Drucker eintragen, zurückgeben, abschließen | Recht „Druckwarteliste betreuen“ |
| Eingereichte Datei ansehen | Recht „Druckwarteliste betreuen“ |
| Eingereichte Datei bearbeiten | zusätzlich Bearbeitungsrecht für das Konto |

Das Betreuungsrecht öffnet keine fremden Konten. Ohne Leserecht für das Konto zeigt der Editor nur
die eingereichte Datei. Änderungen landen nicht auf dem Server, ein Export ist möglich.
Der Zugriff endet, sobald die Datei nicht mehr in der Warteliste steht.
Umgekehrt genügt ein Bearbeitungsrecht für fremde Konten nicht, um die Warteliste zu betreuen.

## Ablauf

1. **Einreichen:** Konto und Datei wählen, bei Bedarf einen Kommentar schreiben. Ohne Suche erscheinen
   das eigene Konto und Konten mit einer Dateispeicherung in der letzten Stunde. Dateien stehen mit
   Vorschaubild und Bearbeitungszeit in der Liste, die neueste zuerst. Die Betreuung kann eine Datei auch in
   der Entwürfe-Ansicht über das Kartenmenü „In die Druckwarteliste“ aufnehmen. Die Datei steht danach mit
   **?** am Ende der Liste und bleibt bearbeitbar. Den Kommentar ändert danach nur die Betreuung.
2. **Freigeben:** Die Betreuung klickt auf **?**, daraus wird ein **Haken**. Die Datei lässt sich
   weiterhin ansehen und kopieren, aber nicht ändern, umbenennen, verschieben oder löschen.
   Das gilt auch für Ordner, in denen sie liegt.
3. **Vorübergehend entsperren:** Ein Klick auf den Haken nimmt die Freigabe zurück. Die Datei behält
   ihren Platz und wird später erneut geprüft.
4. **Drucken:** Bei einer freigegebenen Datei wählt die Betreuung unter „Im Drucker“ A, B, C oder D.
   Mehrere Dateien dürfen im selben Drucker stehen. Die Datei bleibt gesperrt. Wer die Freigabe
   zurücknimmt, nimmt die Datei auch aus dem Drucker.
5. **Abschließen:** „Fertig“ oder „Zurückgeben“ nimmt die Datei aus der Liste und entsperrt sie.
   Kommentar und Ergebnis bleiben für Besitzer und Einreichende 30 Tage sichtbar.

Die Sperre gilt auch für Lehrkräfte mit Bearbeitungsrecht. Nur wer die Warteliste betreut und das
Konto bearbeiten darf, kann eine freigegebene Datei speichern. Umbenennen, Verschieben und Löschen
sind bis zur Rücknahme der Freigabe für alle gesperrt.

## Übersicht im Editor

Unten links steht neben dem Kontomenü ein eigener Knopf mit der Anzahl offener Einreichungen. Er klappt eine
kurze Liste mit Status und Drucker auf. Die Betreuung sieht die ganze Warteliste, alle anderen unter
„Zum Drucken einreichen“ nur ihre eigenen Einreichungen. Die Übersicht lädt beim Öffnen und alle zwei
Minuten neu. Das verlängert die Sitzung nicht.

## Tabelle

Spalten: Griff, Vorschaubild mit Dateinamen, Name (Klasse), Einreichung/Freigabe, Kommentar, Aktionen.
Zeilen lassen sich am Griff ziehen oder mit den Pfeiltasten verschieben. Kommentare speichern sich
beim Verlassen des Feldes. Auf schmalen Bildschirmen wird jede Zeile zu einem Block.

Hinweise in der Tabelle:

- **Zuletzt / Nach der Freigabe gespeichert:** Die Datei wurde nach dem Einreichen oder durch die
  Betreuung nach der Freigabe noch einmal gespeichert.
- **Datei umbenannt, verschoben oder gelöscht:** Eine Freigabe ist nicht möglich. Die Einreichung
  zurückgeben und die Datei neu einreichen lassen.

## Grenzen

- Höchstens 10 offene Einreichungen je Konto, 1.000 Einreichungen insgesamt und 1.000 Zeichen je Kommentar.
  Eine Datei kann nur einmal offen eingereicht sein.
- Fertige und zurückgegebene Einreichungen werden 30 Tage nach dem Abschluss beim nächsten Aufruf der
  Seite gelöscht. Projektdateien bleiben unberührt.
- Jede Aktion nennt den zuletzt gesehenen Stand. Ein veralteter Stand wird abgelehnt.
- Eine im Editor geöffnete Datei erfährt von einer Freigabe erst beim nächsten Speichern. Die
  Änderungen stehen dann nur im Editor und lassen sich exportieren.
- Nicht enthalten: Termine, Material, Farbe, Stückzahl, Rückfragen, Benachrichtigungen
  und Kopien der Entwürfe.

## Prüfung

- Rechte, Ablauf, Sperre, eingeschränkte Ansicht, Reihenfolge und Löschfrist:
  `tests/integrated_storage_http_test.py`.
- Ablauf im Browser mit synthetischen Konten: `tests/cad_http_test.py`.
- Paketinhalt und Erhalt der Einreichungen bei Updates: `tests/cad_build_test.py`,
  `tests/install_storage_test.py`, `tests/install_cad_test.py`.
