# Entwicklungsstand

Stand: 22.12.2026. Einstieg über `AGENTS.md`, `README.md` und `CONTRIBUTING.md`.
Begriffe: [Glossar](../GLOSSARY.md). Geplante Entwicklung: [Roadmap](roadmap.md).

## Technischer Stand

Der PHP-Wrapper verbindet OIDC-Anmeldung mit persönlichen Layerling-Projekten,
Betreuungs-/Adminrechten, Vorlagen und einem kontrolliert gebauten statischen CAD-Export.
Das [OIDC-Profil](oidc-profile.md) legt Anzeigename, Endpunkte, Scopes und Claim-Zuordnungen
fest. Paketierte Profile und Berechtigungsbindungen liegen in der privaten App.
Öffentliche Quellen und Tests verwenden ausschließlich reservierte Beispieladressen.

Der Editor wird aus dem Pin in `upstream.lock.json` gebaut; Adapter und zusätzliche
Runtime-Prüfsummen stehen in `config/cad-adapter.lock.json`. Die vorhandenen Firefox-
Upload- und SVG-Silhouettenkorrekturen sind enthalten. Eine Internetverbindung und
getrennte Browserprofile sind für die erste Version vorgesehen.

Der CAD-Kandidatenbau kann mit `--layerling-commit` einen kompatiblen Nachfolger des
geprüften Pins verwenden. Paket und Buildbericht nennen den tatsächlich gebauten Commit.
Änderungen an Adapter-Eingabedateien, Speicher-Backend oder npm-Abhängigkeiten erfordern
eine gesonderte Prüfung und Aktualisierung des Pins. Die Runtime-Prüfsummen gelten weiter.

Der Pin steht auf Layerling 1.211.0 (`f2ec96111`) mit Manifold 3.5.5 und OCCT 5.28.0.
Der CAD-Adapter hält bei allen Rücksprüngen zur Übersicht den ausgewählten Projektbereich
unter `/cad.php`. Der Schul-Build deaktiviert die Live-Ankündigungen von GitHub.
Der OCCT-Adapter für die Content Security Policy wird weiterhin angewendet.

Mit dem Wechsel von 1.165.2 (`c3fb723e0`) wurden diese Stellen angepasst:

- `moveFolderTo` verschiebt Ordner innerhalb eines Dateibereichs. Der Wrapper behandelt es
  als Schreibzugriff; es zählt nicht als Projektspeicherung.
- Layerlings eigene Lehrkräfte- und Einbettungsfreigaben (`LAYERLING_TEACHERS`,
  `LAYERLING_EMBED_HOST_ORIGINS`) werden bei jedem Speicherzugriff geleert. Über den Zugriff
  entscheidet allein der Rechtevertrag des Wrappers.
- Das Löschen von Exporten verwendet dieselben Sperrdateien mit Token wie das neue `store.php`.
- Layerling legt beim direkten Aufruf `?editor=1` jetzt selbst einen Entwurf an. Der Adapter
  speichert ihn zuerst auf dem Server; schlägt das fehl, bleibt die Übersicht geöffnet.
- Vom Editor selbst gebildete Vorschaubild-Adressen nennen den ausgewählten Eigentümer.
- Der Umbenennungs-Patch für eigene Formen entfällt; Layerling nutzt die revisionsgeprüfte
  Operation jetzt selbst.
- Der MCP-Client ist an den neuen Transport angepasst. Die Brücke kennt die Abmeldung eines
  Editors, erlaubt Befehle bis 13 Minuten und nimmt Ergebnisse aus Hintergrund-Tabs an.
- Paket und Installer liefern die Tabellen für Braille Grade 2 aus. Layerlings Einbettungs-
  und Markenseiten sind ausgeschlossen.

Rechte werden aus validierten SSO-Claims und dem privaten Principal-Register abgeleitet.
Es gibt keinen IDM-/LDAP-Hintergrundabgleich. Die letzte Schülerzuordnung gilt bis zur
nächsten Anmeldung des Eigentümers. Der Rechtevertrag ist in den
[Architekturentscheidungen](adr/0001-sso-claims.md) und im
[Berechtigungsmodell](sso-berechtigungsmodell.md) dokumentiert.

Dateien und CAD-Vorlagen nutzen eine gemeinsame Kopfzeile und ein responsives
Stylesheet mit Schrift und Farbwerten aus dem Layerling-Dashboard. Das CAD-Paket
liefert das vorhandene Layerling-Logo, im reinen Dateitest steht der Schriftzug
allein. Die Dateiansicht bricht lange Pfade um und setzt beim Ordnerwechsel den
Tastaturfokus auf die Ordnerüberschrift. Kopiererfolg und Namenskonflikte erscheinen
am Formular der ausgewählten Vorlage.

Die Rechteverwaltung nutzt dieselbe Gestaltung. Gespeicherte Regeln erscheinen
auf schmalen Ansichten mit beschrifteten Feldern. Bei Eingabefehlern bleiben
die Formularwerte zur Korrektur erhalten. Haben sich die Gruppenvorschläge
inzwischen geändert, müssen betroffene Gruppenaccounts erneut gewählt werden.

Die Kontoseite und der manuelle Anmeldeeinstieg verwenden dieselbe Gestaltung.
Im Konto stehen Name, Account und Klasse vor den aufklappbaren Angaben zu Rollen
und Gruppen. Das Stylesheet ist auch im reinen SSO-Testpaket enthalten.

Bei fehlgeschlagenen SSO-Anmeldungen zeigt die Fehlerseite jetzt einen festen
technischen Fehlercode und eine kurze Einordnung. Zulässige Detailcodes wie ein
OAuth-Fehlercode oder der betroffene Claim helfen bei der Diagnose; Freitext des
Anmeldedienstes und interne Serverfehlerdetails werden nicht ausgegeben.
Bei einem abgelehnten Rollen-Claim schreibt der Wrapper unter `sso-layerling oidc_role_mismatch`
eine Zusammenfassung ins PHP-Fehlerprotokoll: die Rollenzahl, einen festen Formfehler
(`invalid_role_list`, `invalid_role_id`, `duplicate_role_id`) oder, bei abweichenden
Rollen-IDs, wie viele Rollen nur im ID-Token und wie viele nur in den Kontodaten stehen.
Weil der Zugang zum PHP-Fehlerprotokoll beim Hoster nicht belegt ist, zeigt die Fehlerseite
denselben Befund als festen Kurzcode unter „Rollenabgleich“ mit deutscher Erläuterung, etwa
`ids:0-1` oder `userinfo:invalid_role_list`. Token, Rollen-IDs, Feldnamen und Feldwerte werden
weder angezeigt noch protokolliert.

Befund im Betrieb: `same-ids:values:displayname:text:1-1` bei einem Konto mit englischer
IServ-Kontosprache. Der Anbieter übersetzt den Rollennamen nur in einer der beiden Antworten.
Seit [ADR 0003](adr/0003-rollen-claim-konsistenz.md) gilt der Rollen-Claim als konsistent,
wenn beide Antworten dieselbe Menge gültiger Rollen-IDs liefern. Abweichende IDs und
ungültige Listen bleiben abgelehnt; Gruppen werden weiterhin exakt verglichen. Die Regression
mit sieben angenommenen Fällen scheitert mit dem vorherigen Vergleich. Die zuvor zur Ursachensuche
ergänzte Auswertung von Reihenfolge, Feldern und Feldwerten (`same-ids:…`) war danach
nicht mehr erreichbar und wurde entfernt.

Nach einem fehlgeschlagenen Callback blieb der Anmeldekontext bisher im Zustand
`processing`. Jeder neue Anmeldestart im selben Browser endete dann mit `transaction`,
bis das Anmelde-Cookie verschwand oder sechs Stunden vergangen waren. Das verdeckte etwa
den Rollenbefund nach einem ersten `userinfo_mismatch`. Jetzt beendet ein Fehlschlag nach
dem Verbrauch den Versuch als `failed`. Das Neuladen der Fehlerseite bleibt abgelehnt;
ein neuer Start funktioniert. Die Regression prüft Rollen-Konflikt und Abbruch beim
Anmeldedienst; mit dem vorherigen Stand scheitert sie.

Die mit der Diagnose eingeführte CAD-Header-Härtung ist korrigiert: `/cad.php` sendet
wieder `Referrer-Policy: same-origin`, und `connect-src` erlaubt `data:`. Mit
`no-referrer` lehnte die Origin-Prüfung neue Designs und Speicherstände in Firefox
(`foreign_request`) sowie das Abmelden aus der CAD-Fußzeile in allen Browsern ab; ohne
`data:` scheiterte das Hochladen von Vorschaubildern. Der Browsertest ist Chromium-only;
das Firefox-Verhalten ist nur mit einer synthetischen Header-Reproduktion belegt.

Prüfstand vom 25.11.2026 mit PHP 8.4 und neu gebautem Kandidaten aus dem unveränderten Pin:
SSO-HTTP 19/19, CAD-Build 9/9, CAD-HTTP/Browser für IServ 31 Tests bestanden (2 Profiltests
übersprungen). Im synthetischen Campus-Profil bestanden alle Fälle außer dem Browserlauf.
Er scheiterte in 10 von 40 Einzelläufen: neunmal beim Wechsel zum zweiten Schülerkonto
(Vorlagenkopie meldet 409 oder CDP-Timeout bei der Navigation), einmal unter paralleler
Last in der Stufe „offline gate“. Mit der alten `no-referrer`-Zeile trat der Vorlagenfehler
ebenfalls auf; er hängt nicht an der Referrer-Policy. Das IServ-Profil lief nur einmal.

Ursache des Vorlagenfehlers (Befund vom 25.11.2026): Im fehlgeschlagenen Lauf zeigte die
Vorlagenseite die Dateiliste des ersten Schülerkontos, lief also nach dem Cookie-Wechsel
des Tests noch in dessen Sitzung. `NativeSession::open()` setzt die Session-ID per
`session_id()` und startet die Session mit `session.use_cookies=1`. PHP sendet dadurch bei
jeder authentifizierten Antwort erneut `Set-Cookie` mit der bestehenden ID. Eine verspätete
Antwort aus dem Editor des ersten Kontos kann so das alte Cookie nach dem Wechsel wieder
setzen. Der CDP-Timeout passt zum `beforeunload`-Dialog, den Layerling bei noch laufender
Speicherung zeigt; ein solcher Dialog wurde nicht direkt beobachtet. Für „offline gate“ ist
derselbe Cookie-Mechanismus plausibel, aber nicht belegt.

Korrektur: `NativeSession::open()` sendet das Session-Cookie nicht mehr erneut; nur
`issue()` setzt und `revoke()` löscht es ausdrücklich. Das betrifft auch den Betrieb: Nach
einer zweiten Anmeldung im selben Browserprofil ohne vorheriges Abmelden konnte eine späte
Antwort aus einem alten Tab den Browser still auf das vorherige Konto zurückstellen. Die
Regression `test_08b_late_response_from_old_account_keeps_new_login_cookie` scheitert mit
dem alten Stand und besteht mit der Korrektur. Danach bestanden unter PHP 8.4 SSO-HTTP 19,
SSO-Speicher 40, Prototyp-Speicher 35, integrierte Speichertests 22 je Profil, CAD-Build 9
und CAD-HTTP/Browser 32 je Profil. Der Campus-Browserlauf bestand anschließend 15 von 15
Mal unter derselben parallelen Last; ein sporadischer Fehler ist damit seltener geworden,
aber nicht ausgeschlossen.

Die CAD-Bridge reicht Server-403 nicht mehr ungeprüft an Layerling weiter (`d673e75` hatte
das Symptom der Referrer-Policy als Rechteproblem behandelt). Bei `access_denied` prüft sie
die Sitzung erneut und zeigt bei gültiger Anmeldung eine deutsche Berechtigungsmeldung;
jede andere 403-Antwort sperrt den Editor. Der Browsertest erzwingt beide Fälle per
Interception; mit der vorherigen Bridge scheitert er. CAD-Build 9 und CAD-HTTP/Browser 32
je Profil bestanden mit einem neu paketierten Kandidaten.

Das Kontomenü in der CAD-Fußzeile öffnet sich über den Namen des ausgewählten
Kontos. Bei Konten mit der konfigurierten Schülerrolle folgen vorhandene Klassen
in Klammern. Ein fremder Projektbereich trägt den Zusatz „Fremdes Konto“.

Unter `/druck.php` gibt es eine [Druckwarteliste](druckwarteliste.md). Sie ist aktiv, sobald unter
`/rechte.php` eine Regel „Druckwarteliste betreuen“ besteht. Freigegebene Dateien sind gesperrt
([ADR 0004](adr/0004-druckwarteliste.md)). Vor einer Rücksetzung auf ein älteres Paket diese Regeln entfernen,
sonst antwortet der Speicher allen Konten mit 503.
Die Betreuung nimmt Dateien auch über das Kartenmenü der Entwürfe-Ansicht auf und trägt bei
freigegebenen Dateien den Drucker A bis D ein. Die CAD-Fußzeile hat dafür einen eigenen Knopf mit Anzahl
und Kurzübersicht.

## Private Daten und bestehende Installationen

Reale Zugangsdaten, Benutzer-/Gruppenkennungen, Betriebsnotizen und Installationsprotokolle
gehören ausschließlich in ignorierte private Dateien außerhalb öffentlicher Webverzeichnisse.
Sie sind kein Bestandteil dieses Repositories. Öffentliche Testnamen sind als unproblematisch
geprüft. Die fachlichen Zuordnungen sind je Deployment konfigurierbar.

Bestehende Eigentümerbindungen, Projekte und Vorlagen bei Umstellungen erhalten.
Die [Migrationsbeschreibung](installation-und-migration.md) erläutert die Grenzen der
Umbenennung und der neuen Cookie-/Browser-Speichernamensräume.

Die Rechteseite unter `/rechte.php` verwaltet Regeln über die in der privaten `.env`
gesetzte OIDC-Admin-Rolle. Sie ist über das Kontomenü in der CAD-Fußzeile und die
Kontoseite erreichbar.
Der [Rechteleitfaden](sso-berechtigungsmodell.md#rechte-über-die-oberfläche-verwalten)
beschreibt die Priorität der Regeln, Vorlagengruppen und MCP-Freigaben.
Der Gruppenfilter für die Vorlagenverteilung unterstützt zusätzlich reguläre Ausdrücke
in PCRE-Syntax zwischen Schrägstrichen. Die vorhandenen Exakt- und Präfixmuster gelten
weiter. Anzeige und serverseitige Verteilung prüfen dieselben Muster.

## Prüfstand und offene Punkte

Prüfstand vom 24.12.2026 für Druckerfeld, Übersicht, Dateiauswahl und Fußzeile mit PHP 8.4 und neu
gebautem Kandidaten aus dem unveränderten Pin: integrierter Speicher 27 für IServ (2 Profiltests
übersprungen) und 29 für Campus, SSO-Speicher 43, Prototyp-Speicher 38, SSO-HTTP 21, CAD-Build 10,
CAD-Installer 4, SSO-Installer 7, Speicher-Installer 7 und Deployment-Konfiguration 9 bestanden.
CAD-HTTP/Browser mit beiden Profilen in getrennten Läufen bestanden. Der Druckablauf brach dabei zweimal
ab, weil der Test die Rückfrage des Browsers beim Verlassen während eines Speichervorgangs nicht
beantwortete; das ist behoben. Nicht geprüft sind Ziehen per Touch, Firefox, Safari, die gehostete
Installation und der Einsatz im Makerspace.

Prüfstand vom 23.12.2026 für die Druckwarteliste mit PHP 8.4 und neu gebautem Kandidaten aus dem
unveränderten Pin: integrierter Speicher 25 für IServ (2 Profiltests übersprungen) und 27 für
Campus, SSO-Speicher 43, Prototyp-Speicher 38, SSO-HTTP 21, OIDC-Kern 61 Gruppen, CAD-Build 10,
CAD-Installer 4, SSO-Installer 7, Speicher-Installer 7 und Deployment-Konfiguration 9 bestanden.
CAD-HTTP/Browser: 37 für IServ (2 übersprungen) und 39 für Campus, teils in getrennten Läufen.
Der Editorlauf scheiterte im Campus-Profil zweimal, weil der Test die Breite der Kontoseite vor dem Ende
des Ladens maß. Die Prüfung wartet jetzt auf die fertige Seite; danach bestanden je Profil zwei Läufe.
Der Chromium-Ablauf umfasst Einreichen, Ordnen per Maus und Tastatur, Freigabe, Ansicht ohne Kontorecht,
Sperre, Entsperren, Rückgabe und Abschluss. Nicht geprüft sind Ziehen per Touch, Firefox, Safari,
eine gehostete Installation und der Einsatz im Makerspace.

Prüfstand vom 22.12.2026 für Layerling 1.211.0 mit PHP 8.4 und neu gebautem Kandidaten:
Prototyp-Speicher 38, SSO-Speicher 43, SSO-HTTP 21, OIDC-Kern 61 Gruppen, CAD-Build 10,
CAD-Installer 4, SSO-Installer 7, Speicher-Installer 7, Deployment-Konfiguration 9 und
MCP-Client 1 bestanden. Integrierter Speicher: 20 für IServ (2 Profiltests übersprungen),
22 für das synthetische Campus-Profil. CAD-HTTP/Browser: 31 für IServ (2 übersprungen),
33 für Campus. Der Browserlauf prüft auch den direkten Aufruf `?editor=1` und lädt die
Braille-Übersetzung unter der Content Security Policy.

Ein einmaliger Browserlauf legte einen Entwurf mit dem Kandidaten 1.165.2 an und öffnete ihn
nach dem Wechsel auf 1.211.0 aus der Browserkopie und vom Server. Beide Wege ließen sich
weiterbearbeiten und speichern. Dieser Lauf gehört nicht zur Testsuite; er verwendete nur
einen Quader, keine Skizzen, eigenen Formen oder älteren Dateiformate.

Nicht geprüft sind Firefox, eine gehostete Installation und echte Anmeldeserver. Das
Verschieben von Ordnern und die Abmeldung eines MCP-Editors sind nur per HTTP getestet, die
Vorschaubild-Adressen fremder Bereiche nur als Einheit. Geht die Abmeldung beim Schließen
eines Tabs verloren, verfällt der Editor nach 15 Sekunden, während eines Befehls nach
5 Minuten. Stürzt der Editor ab, legt „Neuen Entwurf beginnen“ auf der Fehlerseite den Entwurf
wie bisher nur im Browser an.

Der Pin muss in der verwendeten Layerling-Arbeitskopie vorhanden sein. In einer älteren Kopie
zuerst den Tag `v1.211.0` holen.

Für Layerling 1.165.2 bestanden unter PHP 8.4.19 die CAD-Build-, Installer- und
Deployment-Konfigurationstests sowie beide CAD-HTTP-/Chromium-Läufe für IServ
und das synthetische alternative OIDC-Profil.
Der Browserlauf prüfte unter anderem Wiederöffnen vom Server, getrennte Vorlagenkopien,
MCP sowie STEP- und SVG-Downloads unter der Content Security Policy.

Ein früherer Quellstand wurde mit OIDC-, Speicher-, Paketierungs- und Installerprüfungen
sowie einem neu gebauten CAD-Export geprüft. Zuletzt bestanden sieben CAD-Build-/Paket-
und vier CAD-Installerprüfungen. Im 25er CAD-HTTP-/Browserlauf bestanden 24 Fälle;
ein sporadischer Konflikt beim Kopieren einer Vorlage für das zweite Schülerkonto trat auf.
Die anschließende Einzelwiederholung bestand einschließlich STEP-/SVG-Downloads und
unabhängiger Schülerkopien. Diese Testauffälligkeit ist noch nicht abschließend geklärt.
Historische Ergebnisse sind kein neuer Testlauf nach späteren Änderungen.

Die MCP-Brücke unterstützt die gehostete Freigabe unter PHP-FPM und die lokale
Demo. Der gehostete Token endet mit der zugehörigen SSO-Sitzung. Der Client
wird aus dem gepinnten Layerling-Stand erzeugt. Anleitung: [MCP](mcp-test.md).

## Abnahme der OIDC-Generalisierung

Mit PHP 8.4.19 und dem neu gebauten CAD-Kandidaten aus dem unveränderten Pin
bestanden 26 CAD-HTTP-/Browserfälle für IServ und 28 für das synthetische
Campus-Profil. Dazu gehören Vorlagen, Rollen- und Gruppenrechte, Kontodiagnose,
Klassen sowie lokale MCP-Freigaben. Die integrierten Campus-Dateitests prüften
zusätzlich den Wechsel einer Gruppen-Claim-Zuordnung mit vorhandener Eigentümer-ID.
Der Installer-Test bestätigt die Upgrade-Grenzen bei Änderung des Identitätsclaims
und bei neuer Client-Registrierung mit `sub` als Eigentümerbindung.
Echte Anmeldeserver und gehostetes PHP-FPM wurden in dieser Abnahme nicht verwendet.

## Nächste Schritte

Den sporadischen Vorlagen-Browserkonflikt separat untersuchen. Die [Roadmap](roadmap.md)
hält den Abnahmevertrag für beide Deployment-Profile fest.

Prüfaufrufe: [SSO-Teststand](sso-teststand.md), [CAD-Integration](cad-integration.md).
Commit, Push und Deployment nur im ausdrücklich beauftragten Umfang durchführen.


## Deployment-Vorbereitung

Die CAD-Paketierung verwendet den neutralen Schalter `--hosted-test`. Gehostete Pakete
benötigen weiterhin eine ausdrückliche private Deployment-Konfiguration und einen sauberen
Quellcommit. Für bestehende Installationen sind alte Marker/Layout und neue Zielpfade vor
der Umschaltung gesondert zu migrieren. Ein separates Staging-Ziel benötigt derzeit noch
geprüft konfigurierbare Installer-Pfade. Öffentliche Anleitungen enthalten keine konkreten
SSH-Zugangspunkte; reale Transfer- und Migrationspläne werden privat geführt.
