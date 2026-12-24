# 0004: Druckwarteliste mit eigenem Betreuungsrecht und Dateisperre

Status: angenommen, umgesetzt, Erprobung im Makerspace steht aus (23.12.2026).
Ablauf und Bedienung: [Druckwarteliste](../druckwarteliste.md).

## Anlass

Lernende reichen Entwürfe zum 3D-Druck ein. Die Betreuung prüft sie und arbeitet sie in einer
gemeinsamen Reihenfolge ab. Ein geprüfter Entwurf darf sich bis zum Druck nicht unbemerkt ändern.

Ein erster, nicht veröffentlichter Entwurf leitete die Betreuung aus dem Bearbeitungsrecht für fremde
Konten ab. Damit hätten auch Lehrkräfte die Warteliste betreut, die nichts mit dem Makerspace
zu tun haben. Er wurde verworfen.

## Entscheidung

- Eine Einreichung verweist auf eine Projektdatei im Bereich des Eigentümers. Es entsteht keine Kopie.
- Die Rechteliste erhält die Aktion `print` („Druckwarteliste betreuen“) ohne Zielkonto. Nur sie
  berechtigt zur Tabelle. Sie gewährt keinen Zugriff auf fremde Konten.
- Betreuende ohne Leserecht für ein Konto dürfen ausschließlich die offen eingereichte Datei ansehen.
  Dafür steht `print-<ID der Einreichung>` an der Stelle der Eigentümer-ID. Erlaubt sind nur eine Liste mit
  dieser Datei, ihr Download und ihr Vorschaubild.
- Eine Freigabe sperrt die Datei serverseitig für alle Schreibzugriffe (HTTP 423). Ausgenommen ist
  das Speichern durch Betreuende mit Bearbeitungsrecht für das Konto.
- Die Sperre erkennt die Datei an ihrer Revision. Der gepinnte Speicher verlangt diese ohnehin in
  `If-Match`, um eine vorhandene Datei zu ändern. Ordneraktionen werden am Pfad geprüft.
- Eine vorübergehende Entsperrung ist die Rücknahme der Freigabe. Einen dritten Zustand gibt es nicht.
- Der Drucker (A bis D) ist ein Feld freigegebener Einreichungen und kein eigener Status. So gilt die Sperre
  beim Drucken unverändert weiter (ergänzt am 24.12.2026).
- Betreuende dürfen Dateien aus allen Konten einreichen, die sie lesen dürfen (ergänzt am 24.12.2026).
  Mit einer Freigabe sperren sie damit auch Dateien, die sie selbst nicht bearbeiten dürfen.

## Konsequenzen

- Vor einer Rücksetzung auf ein älteres Paket müssen alle `print`-Regeln entfernt werden. Das ältere
  Paket lehnt sonst die gesamte Rechteliste ab, und der Speicher ist für alle Konten nicht verfügbar.
- Regeländerungen wirken bei der nächsten Anfrage. Ohne erlaubende `print`-Regel entfallen Seite und Sperren.
- Schreibende Speicheranfragen halten während der Ausführung eine gemeinsame Dateisperre der Warteliste.
  Eine Freigabe wartet auf laufende Speichervorgänge und umgekehrt.
- `cad-candidate.py` ergänzt den Editor um das direkte Öffnen einer Serverdatei. Der Anker
  dieser Anpassung ist bei Layerling-Updates zu prüfen, ebenso die Bildung der Revision.
- Einreichungen enthalten Freitext von Minderjährigen und werden 30 Tage nach dem Abschluss gelöscht.
