# Ältere Installationen mit xne auf Exponential 6.0.15 bringen

Zuletzt geprüft: siehe die Tabelle „Was getestet ist" (Abschnitt 7).

Diese Anleitung bringt eine Installation einer älteren Linie mit einem Befehl auf Exponential 6.0.15 (oder den
main-Zweig). Sie behandelt vier Arten von Ausgangsinstallationen, jede in einem eigenen Abschnitt:

1. [Exponential 6.0.0 bis 6.0.14](#1-exponential-600-bis-6014)
2. [eZ Publish 3.10 und 4.x](#2-ez-publish-310-und-4x-und-community-project-builds) (auch Community-Project-Builds 2011 bis 2014)
3. [eZ Publish 5.x, nur Legacy](#3-ez-publish-5x-nur-legacy)
4. [eZ Publish 5.x hybrid (Symfony + Legacy)](#4-ez-publish-5x-hybrid-symfony--legacy)

„eZ Publish" ist der Name des historischen Produkts, von dem die Website kommt; was daraus wird, ist Exponential. Das
Design hinter dieser Anleitung steht in [legacy-upgrades.md](legacy-upgrades.md); den Hintergrund zu jedem Schritt
geben die Kapitel 11, 14, 15 und 17 der Installationsdokumentation von Exponential (`doc/ger-de/installation/`).

## Bevor Sie beginnen (für jede Ausgangsinstallation)

- **Auf einer Kopie proben.** Legen Sie eine Kopie der Website an (Dateien und ein unter anderem Namen eingespielter
  Datenbank-Dump) und führen Sie alles hier zuerst auf der Kopie aus. Versuchen Sie eine Migration nie zum ersten Mal
  auf einer Live-Website.
- **root oder der Eigentümer.** Starten Sie xne als root (es führt die Werkzeuge der Website als Eigentümer von
  `index.php` aus) oder als Eigentümer.
- **PHP.** Exponential 6.0.15 braucht PHP 8.0 oder neuer mit `pdo_mysql` oder `pdo_pgsql`. xne wählt für die Werkzeuge
  des Kernels ein PHP, das das Ziel akzeptiert; auch das PHP des Webservers für die Website muss auf ein solches
  umgestellt werden (der Plan sagt, auf welches).
- **Platz.** Eine Migration baut den neuen Baum neben dem alten (gleicher Ordner, gleiches Dateisystem) und kopiert
  `var/`: Rechnen Sie mit der doppelten Größe der Installation plus dem Datenbank-Dump.
- **Datenbank.** MySQL / MariaDB oder PostgreSQL für eZ-Publish-Ausgangsinstallationen. Der PostgreSQL-Server braucht
  die Erweiterung `pgcrypto` (Paket `postgresql-contrib`).

## Die Befehle (für jede Ausgangsinstallation dieselben)

```bash
xne detect --root=/var/www/vhosts/example.com/doc/www.example.com           # was die Installation ist: „product"
xne plan   --root=... --channel=main                                         # jeder Schritt, nichts wird geändert
xne upgrade --root=... --channel=main --dry-run                              # dasselbe über den Upgrade-Befehl
xne upgrade --root=... --channel=main                                        # Sicherung, Upgrade, Prüfung, automatisches Zurücksetzen
xne rollback --root=...                                                      # zurück zum Stand davor
```

Bis 6.0.15 als Tag veröffentlicht ist, ist das Ziel der main-Zweig (`--channel=main`); danach `--to=v6.0.15`.
`--json` liefert ein JSON-Objekt für Skripte (der Installer nutzt es).

## 1. Exponential 6.0.0 bis 6.0.14

Das normale xne-Upgrade: Die Dateien des Release werden über die Installation geschrieben (Datei-Patch) oder ein
Git-Checkout wird vorwärts bewegt, und das Kernel-eigene `exp:upgrade` bringt die Datenbank aus jedem 6.0.x-Stand auf
6.0.15. Ein Schritt von jeder 6.0.x-Version aus; Einzelheiten (lokale Änderungen, Composer, Git) in
[upgrade-guide.md](upgrade-guide.md).

## 2. eZ Publish 3.10 und 4.x (und Community-Project-Builds)

`xne detect` meldet `product: ezpublish4` (oder `ezpublish-cp` für einen Community-Project-Build) und `method: migrate`.

Was geschieht, der Reihe nach:

1. **Sicherung.** Die Datenbank wird gesichert und zurückgelesen (geprüft). Der alte Baum wird Datei für Datei
   aufgelistet (Größe und Prüfsumme). Bevor das gelingt, wird nichts geändert.
2. **Ein neuer Baum** entsteht neben der Installation (`<root>.xne-stage-<id>`): das Release, dann aus dem alten Baum
   `settings/override`, `settings/siteaccess`, `config.php`, `config.cluster.php`, `var/` ohne Caches, die eigenen
   Designs und die eigenen Erweiterungen der Website. Alte mitgelieferte Erweiterungen werden nicht übernommen: Das
   Release bringt seine eigenen mit (Tabelle „Erweiterungen" unten).
3. **Einstellungen** werden im neuen Baum aktualisiert (Tabelle „Einstellungen" unten); der Plan nennt jede Änderung.
4. **Bibliotheken**: Die Bibliotheken-Stufe des Kernels führt Composer im neuen Baum aus.
5. **Datenbank**, in der Reihenfolge der Exponential-Dokumentation (14.5):
   - MyISAM-Tabellen zu InnoDB, eine Datenbank, die nicht UTF-8 ist, zu UTF-8 (die Kernel-Skripte
     `ezconvertmysqltabletype.php` und `ezconvertdbcharset.php`);
   - jede Update-Datei von der Version der Datenbank bis 6.0.0, ganz und in der Reihenfolge
     (`update/database/<engine>/`), mit `updateimagesystem.php` vor der 4.1-Datei, wenn `ezimage` Zeilen hat;
   - die Reparaturskripte jeder durchlaufenen Version (`update/common/scripts/`), gegen das fertige Schema;
   - das Kernel-eigene `exp:upgrade` von 6.0.0 bis 6.0.15.
6. **Prüfung im neuen Baum**: Die Kommandozeile startet, die Inhaltszahlen (Objekte, Knoten, Benutzer, Klassen) sind
   dieselben wie vorher, die Datenbank verzeichnet 6.0.15, der Kernel meldet nichts Ausstehendes.
7. **Tausch**: Der alte Baum wird zu `<root>.xne-old-<id>`, der neue nimmt seinen Platz ein. Das Document Root ändert
   sich nicht.

Scheitert etwas, stellt xne die Datenbank wieder her und setzt den alten Baum zurück an seinen Platz
(`<root>.xne-failed-<id>` behält den neuen zur Ansicht). Der alte Baum wird nie beschrieben, daher bringt ein Rollback
ihn Byte für Byte zurück.

**Nach der Migration**

- Stellen Sie das PHP der Website auf 8.x um, wenn der Plan es sagt (Plesk: Websites & Domains > PHP).
- Prüfen Sie die Startseite und die Anmeldung der Administration jedes Siteaccess.
- Lesen Sie die Warnungen des Plans: YUI-Schlüssel, alte Override-Blöcke der Administration, Override-Blöcke ohne
  `Priority`.
- Ihre eigenen Erweiterungen wurden mit `php -l` und `exp:checkclasses` geprüft; portieren Sie, was dort aufgeführt
  ist, auf PHP 8 (Kapitel 14.9 der Dokumentation).
- Der alte Baum bleibt als `<root>.xne-old-<id>` liegen,, bis Sie ihn nach der Prüfung der Website selbst entfernen.

## 3. eZ Publish 5.x, nur Legacy

Der Legacy-Baum allein: 5.0 bis 5.4, Community Project 2013.x und 2014.x ohne Symfony, und die 5.90-Linie (2015.01,
2017.x). `xne detect` meldet `ezpublish5-legacy` oder `ezpublish-cp`. Alles läuft wie in Abschnitt 2; eine
5.4-Datenbank braucht vor `exp:upgrade` nur die Datei von 5.4 auf 6.0.0, und die 5.x-Reparaturskripte laufen so, wie
Schritt 7 in 15.7 der Dokumentation es verlangt.

## 4. eZ Publish 5.x hybrid (Symfony + Legacy)

Ein Projekt mit `ezpublish/` (oder `app/`), `ezpublish_legacy/`, `web/` und `src/`. `xne detect` meldet
`ezpublish5-hybrid`, ob `--root` das Projekt oder sein `ezpublish_legacy/` nennt.

- **Das Projekt wird nie beschrieben.** Die eigenständige Exponential-Installation kommt in einen neuen Ordner, den
  Sie benennen:

  ```bash
  xne plan    --root=/srv/projekt --channel=main --into=/srv/projekt-exponential
  xne upgrade --root=/srv/projekt --channel=main --into=/srv/projekt-exponential
  ```

- **Was Symfony** in den Legacy-Kernel einspeiste, wird in die INI-Dateien der neuen Installation geschrieben
  (Kapitel 15.6): die Datenbank (Doctrine-Verbindung), das Geheimnis des Formular-Tokens (`secret`), `VarDir`, die
  Liste der Siteaccesses, der Standard-Siteaccess, die Zuordnung (`URIElement`, `Map\URI`, `Map\Host`, `HostElement`;
  andere Matcher werden Ihnen aufgelistet) und die Sprachen jedes Siteaccess. Passwort und Geheimnis werden erst beim
  Schreiben gelesen und nie ausgegeben.
- **Die gemeinsame Datenbank.** Die neue Installation nutzt die Datenbank des Projekts. Sobald die Migration gelaufen
  ist, funktioniert das Symfony-Frontend des alten Projekts nicht mehr mit ihr: Stellen Sie das Document Root des
  Webservers gleich danach auf den `--into`-Ordner um (das Ergebnis sagt, wie). Die Symfony-Seite (Bundles in `src/`,
  Routen, Twig-Templates) wird im Plan aufgelistet und bleibt im Projekt: Schreiben Sie, was Sie brauchen, als
  Erweiterungen neu (Kapitel 15.4).
- **Ein Rollback** schiebt die neue Installation beiseite und stellt die Datenbank wieder her; das Projekt wurde nie
  geändert.

## 5. Erweiterungen

| Was die alte Website hat | Was xne tut |
|---|---|
| `ezjscore`, `ezoe`, `ezformtoken` | die Kopien des Release (im Kernel) |
| eine Erweiterung, die das Release installiert (`ezwebin`, `ezflow`, `ezodf`, `ezmultiupload`, `ezstarrating`, `ezgmaplocation`, `eztags` ...) | das Paket des Release; der alte Ordner wird nicht übernommen |
| `ezdhtml` | ersetzt durch `ezoe` (seit 4.1) |
| eine umbenannte oder abgelöste Erweiterung (`ezscriptmonitor` -> `expqueue`, `ezwt` -> `expwt`, `ezprestapiprovider` -> `ezprestapi`, `ezie` -> `expimageeditor` ...) | der Nachfolger wird verlangt und aktiviert, der alte Name verlässt `ActiveExtensions` |
| ein offizielles Paket (`ezfind`, `ezcomments`, `ezsi`, Erweiterungen aus dem App Store ...) | `composer require se7enxweb/<name>` in der Bibliotheken-Stufe |
| `ez_network` | aus `ActiveExtensions` entfernt; es band die Website an einen Support-Dienst, den es nicht mehr gibt |
| alles andere (Ihr Eigenes) | unverändert übernommen, geprüft mit `php -l` und `exp:checkclasses` |

Die Liste stammt aus der offiziellen Statusliste der Exponential-Pakete und wird mit xne ausgeliefert
(`data/legacy-extensions.json`).

## 6. Einstellungen

| Alt | Neu |
|---|---|
| `DatabaseImplementation=ezmysql` | `ezmysqli` |
| `*.ini.append`, `*.ini.php` | umbenannt in `*.ini.append.php` mit dem INI-Kopf |
| `ActiveExtensions[]` | wie in Abschnitt 5, die Reihenfolge bleibt |
| `[HTMLForms] Secret` fehlt oder ist zu kurz | ein neuer Zufallswert (6.0.15 lehnt einen POST ohne gültiges Formular-Token ab) |
| `Charset` nicht `utf-8` | `utf-8`, nachdem die Datenbank umgewandelt wurde |
| YUI-Schlüssel in `ezjscore.ini`, Override-Blöcke `[window_controls]` / `[windows]` der Administration | als Warnungen aufgeführt: entfernen Sie sie |

## 7. Kompatibilität und Grenzen

| Ausgangsinstallation | MySQL / MariaDB | PostgreSQL | SQLite / MongoDB | Oracle |
|---|---|---|---|---|
| Exponential 6.0.0 bis 6.0.14 | ja | ja | ja (SQLite ab 6.0.1, MongoDB 6.0.14) | ja (Kernel-Schritte von 6.0.15) |
| eZ Publish 3.10, 4.0 bis 4.7 | ja | ja | keine Kette: zuerst unter MySQL / PostgreSQL migrieren | abgelehnt (Falle), geplant |
| Community Project 2011 bis 2014, nur Legacy | ja | ja | nein | abgelehnt |
| eZ Publish 5.0 bis 5.4, 2015.01, 2017.x nur Legacy | ja | ja | nein | abgelehnt |
| eZ Publish 5.x hybrid | ja | ja | nein | abgelehnt |
| eZ Publish 3.9 und älter | abgelehnt: bringen Sie die Website zuerst mit dem 3.10-Release auf 3.10 | | | |
| eZ Platform / Ibexa (ohne Legacy-Baum) | wird nicht als Ausgangsinstallation erkannt: siehe Kapitel 16 der Dokumentation | | | |

**Was getestet ist** (Integrationstests auf Wegwerf-Installationen, jeweils mit exaktem Rollback): siehe
[testing.md](testing.md), Abschnitt „Migrations".

**Nicht umgewandelt:** Symfony-Code (Bundles, Twig-Templates, Routen), der Feldtyp `ezrichtext` (blockiert: auf der
alten Website zuerst umwandeln, Kapitel 15.8), die Datenbank-Cluster-Handler `eZDBFileHandler` / `eZFS2FileHandler`
(blockiert: die Dateien auf der alten Website zuerst mit `clusterize.php -u` zurückholen).

## 8. Fehlerbehebung

| Meldung | Was zu tun ist |
|---|---|
| `trap legacy-duplicate-digest-addresses` | auf der alten Website die älteste Zeile jeder Adresse behalten (das DELETE in Kapitel 14.5.3), neu planen |
| `trap legacy-charset-mixed` | Tabellen in latin1, während die Website utf-8 angibt: Finden Sie heraus, wie die Bytes gespeichert wurden (eine Seite mit Nicht-ASCII-Text), wandeln Sie auf einer Kopie um, planen Sie neu |
| `trap legacy-pg-pgcrypto` | das contrib-Paket von PostgreSQL auf dem Datenbankserver installieren |
| `trap legacy-ezrichtext` | `ezrichtext`-Felder auf der alten Website in `ezxmltext` umwandeln (Kapitel 15.8) |
| `trap legacy-db-cluster` | `php bin/php/clusterize.php -u` auf der alten Website, dann neu planen |
| `database: the database has no readable version row` | das Schema prüfen (Kapitel 11.2) und `--schema-version=<x.y.z>` angeben |
| `the update chain of mysql stops at ...` | der Baum `update/database` des Release ist unvollständig; melden, keine Dateien von Hand ausführen |
| `<script> failed (exit n)` bei den Reparaturskripten | die Migration wurde zurückgesetzt; die Ausgabe des Skripts steht im Ergebnis; die Daten auf der alten Website korrigieren (oder melden) und erneut starten |
| `health: <table> had n rows before ...` | ein Schritt hat Inhalte verloren oder hinzugefügt: die Migration wurde zurückgesetzt; mit der Sicherungs-ID melden |
| `a hybrid project is left as it is: name the folder ... with --into` | `--into=<neuer Ordner>` angeben |
| `ROLLBACK FAILED` | anhalten; sofort einen Menschen mit der Sicherungs-ID informieren: Der Dump liegt im Sicherungsordner, der alte Baum ist `<root>.xne-old-<id>` |

Reparieren Sie einen halb fertigen Lauf nie von Hand: Lassen Sie xne zurücksetzen, beheben Sie die Ursache und
starten Sie erneut.
