<?php
/* ══════════════════════════════════════════════════════════
   TONFLÜSTERN — ZENTRALE EINSTELLUNGEN
   ══════════════════════════════════════════════════════════
   Hier änderst du alles Wichtige. Die anderen PHP-Dateien
   musst du nicht anfassen.
══════════════════════════════════════════════════════════ */

/* Plätze pro Tag */
const MAX_PER_DAY = 18;

/* An welche Adresse gehen die Anfragen? */
const EMPFAENGER = 'keramikcafe@tonfluestern.de';

/* Passwort für die Übersichtsseite admin.php
   >>> ÄNDERE DIESES PASSWORT <<<                            */
const ADMIN_PASS = 'jCXIIKrxGTEeAZtL';

/* Öffnungszeiten. 0=So 1=Mo 2=Di 3=Mi 4=Do 5=Fr 6=Sa */
const OPEN_HOURS = [
  3 => '15:00 – 18:00 Uhr',   // Mittwoch
  4 => '15:00 – 18:00 Uhr',   // Donnerstag
  5 => '15:00 – 20:00 Uhr',   // Freitag
];
const REQUEST_DAYS = [6, 0];  // Samstag, Sonntag – auf Anfrage
const CLOSED_DAYS  = [1, 2];  // Montag, Dienstag – geschlossen

/* Wie weit im Voraus darf gebucht werden (Tage)? */
const VORLAUF_TAGE = 365;

/* Welche Angebote koennen angefragt werden?
   Aendere hier, wenn ein Angebot dazukommt oder wegfaellt —
   Formular und Pruefung ziehen die Liste automatisch nach. */
const ANGEBOTE = ['Keramik bemalen', 'Töpfern'];

/* Zu welchem Anlass kommen die Gaeste? Steht als Auswahl im
   Formular. Wer den letzten Eintrag waehlt, muss zusaetzlich
   kurz beschreiben, worum es geht — sonst waere "Sonstiges"
   eine Antwort, mit der sich nichts anfangen laesst.
   Aenderst du die Liste, zieht die Pruefung automatisch nach;
   die Auswahl in der index.html musst du dann mitaendern. */
/* ACHTUNG: Diese Liste steht ein zweites Mal in index.html im
   Auswahlfeld "Anlass" — die Seite ist reines HTML und kann die
   Werte von hier nicht lesen. Wird hier etwas geaendert, muss es
   dort mitgeaendert werden, sonst weist der Server ab, was im
   Formular waehlbar war. */
const ANLAESSE        = [
    'Einfach so',
    'Töpferwerke bemalen',
    'Geburtstag',
    'Kindergeburtstag',
    'Junggesellenabschied',
    'Babyparty',
    'Babybauchschale',
    'Frauenabend',
    'Männerrunde',
    'Team-Event',
    'Schulklasse oder Kindergruppe',
    'Familienfeier',
    'Sonstiges',
];
const ANLASS_FREITEXT = 'Sonstiges';

/* ── Bewertungen ──────────────────────────────────────────
   Eine Bewertung erscheint NICHT sofort. Sie landet erst in
   der Uebersicht und wird dort freigegeben. Alles andere waere
   fahrlaessig: ein oeffentlich beschreibbares Feld im Netz ist
   innerhalb von Tagen voller Werbung, und bis jemand es merkt,
   steht sie auf der Startseite.

   BEWERTUNGEN_AN auf false setzt das Ganze still: das Formular
   verschwindet, bereits freigegebene Bewertungen bleiben stehen. */
const BEWERTUNGEN_AN      = true;
const BEWERTUNG_MAX_ZEICHEN = 800;      // Laenge des Textes
const BEWERTUNG_ANZEIGE     = 12;       // wie viele auf der Seite erscheinen
const BEWERTUNG_SPERRE_MIN  = 10;       // Minuten, bevor dieselbe Person erneut schreiben darf

/* Schluessel fuer den Kalender-Abo-Link (kalender.php).
   Er steht in der Adresse, die du in deinem Kalender eintraegst,
   und schuetzt die Kundendaten vor fremdem Zugriff.
   Aenderst du ihn, musst du das Abo im Kalender neu einrichten. */
const KALENDER_KEY = 'omlry06src94to43dz477kss4cb5';

/* Sollen die Ruhetage (siehe CLOSED_DAYS) als wiederkehrende
   Eintraege im Kalender-Abo stehen? Dann steht an jedem Montag und
   Dienstag "Geschlossen – Ruhetag" im Google Kalender. Auf false
   setzen, wenn das dort zu unruhig wird. */
const KALENDER_RUHETAGE = true;

/* Adresse, unter der sich im Webmail direkt eine neue E-Mail
   verfassen laesst. {to}, {subject} und {body} werden eingesetzt.

   Eingetragen ist das Hetzner-Webmail (Horde, dynamische Ansicht).
   Sollte der Knopf einmal ins Leere fuehren, setze den Wert auf einen
   leeren Text ('') — dann oeffnet sich das Standard-Mailprogramm.
   "Text kopieren" funktioniert unabhaengig davon immer.            */
const WEBMAIL_COMPOSE = 'https://webmail.your-server.de/imp/dynamic.php?page=compose&to={to}&subject={subject}&body={body}';

/* Automatische Eingangsbestaetigung an die Kundin oder den Kunden.
   Auf false setzen, wenn keine automatische Antwort verschickt werden soll. */
const AUTO_ANTWORT = true;

/* Wie schnell wird geantwortet? Steht so in der Mail und auf der
   Website. Bewusst ohne feste Stundenzahl — eine Frist waere ein
   Versprechen, das an einem vollen Tag im Laden nicht immer zu
   halten ist. */
const ANTWORTFRIST = 'so schnell wie möglich';

/* ── Wochenend-Bloecke ──
   Samstag und Sonntag laufen in zwei festen Zeitfenstern. Jeder
   Block hat seine eigenen MAX_PER_DAY Plaetze — wer vormittags
   bucht, nimmt niemandem am Nachmittag etwas weg.

   Der Text ist zugleich der gespeicherte Wert: Er steht so in der
   Anfrage, in den Mails, in der Uebersicht und im Kalender. Wird
   hier etwas geaendert, behalten bereits gespeicherte Anfragen
   ihren alten Text — der zaehlt dann als eigener Block. */
const WOCHENEND_BLOECKE = [
    '11:00 – 14:00 Uhr',
    '15:00 – 18:00 Uhr',
];

/* Gruss am Ende aller Nachrichten an Kundinnen und Kunden —
   in den automatischen Mails wie in den Vorlagen der Uebersicht. */
const GRUSS = "Liebe Grüße\nTatjana\nTonflüstern\nwww.tonfluestern.de";

/* Ausfuehrliche Absenderangaben, falls sie irgendwo gebraucht werden */
const ABSENDER = "Herzliche Grüße\nTatjana Bleim-Muntanion\nTonflüstern – Keramikcafé\nHauptstraße 43, 64711 Erbach\nTelefon: +49 152 29221996";


/* ══════════════════════════════════════════════════════════
   AB HIER TECHNIK — normalerweise nichts zu ändern
══════════════════════════════════════════════════════════ */

const DATA_DIR  = __DIR__ . '/daten';
const LOCK_FILE = DATA_DIR . '/.lock';

/* Die Datendatei endet bewusst auf .php und beginnt mit einer
   Abbruch-Anweisung. Sollte jemand sie direkt im Browser
   aufrufen, führt der Server sie als PHP aus, das Skript bricht
   sofort ab und gibt nichts preis. Der Schutz greift also auch
   dann, wenn die .htaccess einmal nicht wirken sollte.        */
const DATA_FILE  = DATA_DIR . '/anfragen.php';
const DATA_GUARD = "<?php exit; /* Datendatei – kein direkter Zugriff */ ?>\n";

/** Datenverzeichnis anlegen und gegen Web-Zugriff schützen. */
function daten_verzeichnis(): void {
    if (!is_dir(DATA_DIR)) {
        @mkdir(DATA_DIR, 0775, true);
    }
    $ht = DATA_DIR . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht,
            "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n" .
            "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n"
        );
    }
    $idx = DATA_DIR . '/index.html';
    if (!file_exists($idx)) {
        @file_put_contents($idx, '');
    }
}

/**
 * Alle Daten laden.
 *
 * Gibt NULL zurueck, wenn die Datei zwar existiert, aber nicht gelesen
 * oder nicht ausgewertet werden kann. Das ist wichtig: frueher lieferte
 * diese Funktion in dem Fall eine leere Struktur, die anschliessend
 * ueber den echten Bestand geschrieben wurde — ein einziger Lesefehler
 * haette alle Buchungen geloescht.
 *
 * Eine noch nicht angelegte Datei ist dagegen kein Fehler und liefert
 * die leere Struktur.
 */
function daten_laden(): ?array {
    $leer = ['anfragen' => [], 'manuell' => [], 'manuell_art' => [],
             'manuell_block' => [], 'bewertungen' => [],
             'wochenende_zu' => false, 'wochenende_tage' => []];

    if (!is_file(DATA_FILE)) {
        return $leer;                       // gibt es noch nicht — in Ordnung
    }

    $roh = @file_get_contents(DATA_FILE);
    if ($roh === false) {
        return null;                        // vorhanden, aber unlesbar
    }
    if (trim($roh) === '') {
        return null;                        // leergelaufen — verdaechtig
    }

    // Schutz-Präfix abschneiden (auch mit vorangestelltem BOM)
    $roh = preg_replace('/^\xEF\xBB\xBF/', '', $roh);
    if (strncmp($roh, '<?php', 5) === 0) {
        $nl = strpos($roh, "\n");
        if ($nl === false) {
            return null;                    // Guard ohne Zeilenumbruch — defekt
        }
        $roh = substr($roh, $nl + 1);
    }

    $d = json_decode($roh, true);
    if (!is_array($d)) {
        return null;                        // kaputtes JSON
    }

    return [
        'anfragen'    => is_array($d['anfragen']    ?? null) ? $d['anfragen']    : [],
        'manuell'     => is_array($d['manuell']     ?? null) ? $d['manuell']     : [],
        /* Zu jedem Handeintrag kann stehen, wie der Tag nach aussen
           heissen soll: 'zu' fuer geschlossen, 'voll' fuer ausgebucht.
           Fehlt der Eintrag — etwa bei aelteren Daten —, entscheidet
           wie bisher die Anzahl.                                    */
        'manuell_art' => is_array($d['manuell_art'] ?? null) ? $d['manuell_art'] : [],
        /* Von Hand geblockte Plaetze fuer ein einzelnes
           Wochenend-Zeitfenster: je Datum eine Liste
           Zeitfenster => Anzahl. Der Eintrag in 'manuell' gilt
           weiterhin fuer den ganzen Tag. */
        'manuell_block' => is_array($d['manuell_block'] ?? null) ? $d['manuell_block'] : [],
        // Kam spaeter dazu: aeltere Datendateien haben den Schluessel
        // nicht. Fehlt er, ist das kein Fehler, sondern nur leer.
        'bewertungen' => is_array($d['bewertungen'] ?? null) ? $d['bewertungen'] : [],
        /* Wochenend-Anfragen voruebergehend gestoppt? Samstag und
           Sonntag laufen auf Anfrage; sind genug Anfragen da, laesst
           sich das in der Uebersicht abschalten, ohne einzelne Tage
           blocken zu muessen. Fehlt der Schluessel, ist offen. */
        'wochenende_zu' => (bool)($d['wochenende_zu'] ?? false),
        /* Einzelne Wochenendtage, fuer die keine Anfragen mehr
           angenommen werden — etwa weil der Tag schon voll ist.
           Wirkt unabhaengig vom Schalter fuer alle Wochenenden. */
        'wochenende_tage' => array_values(array_filter(
            is_array($d['wochenende_tage'] ?? null) ? $d['wochenende_tage'] : [],
            fn($t) => is_string($t) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)
        )),
    ];
}

/** Wie daten_laden(), aber nie null — fuer reine Leseansichten. */
function daten_laden_sicher(): array {
    return daten_laden() ?? ['anfragen' => [], 'manuell' => [], 'manuell_art' => [],
                             'manuell_block' => [], 'bewertungen' => [],
                             'wochenende_zu' => false, 'wochenende_tage' => []];
}

/** Daten atomar speichern (erst in temporäre Datei, dann umbenennen). */
function daten_speichern(array $d): bool {
    daten_verzeichnis();
    $json = json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    // Vorherigen Stand sichern, damit ein Fehlgriff reparierbar bleibt
    if (is_file(DATA_FILE)) {
        @copy(DATA_FILE, DATA_FILE . '.bak');
    }

    $tmp = DATA_FILE . '.tmp';
    if (@file_put_contents($tmp, DATA_GUARD . $json, LOCK_EX) === false) {
        return false;
    }
    return @rename($tmp, DATA_FILE);
}

/**
 * Führt $fn exklusiv aus — verhindert, dass zwei gleichzeitige
 * Anfragen sich gegenseitig überschreiben.
 * $fn bekommt die Daten per Referenz und gibt einen Rückgabewert zurück.
 */
function mit_sperre(callable $fn) {
    daten_verzeichnis();

    $fh = @fopen(LOCK_FILE, 'c');
    if ($fh !== false) {
        @flock($fh, LOCK_EX);
    }

    try {
        $d = daten_laden();

        // Bestand nicht lesbar -> auf keinen Fall darueber schreiben
        if ($d === null) {
            throw new RuntimeException('Datenbestand nicht lesbar');
        }

        $r = $fn($d);

        if (!daten_speichern($d)) {
            throw new RuntimeException('Datenbestand nicht speicherbar');
        }

        return $r;
    } finally {
        if ($fh !== false) {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }
}

/** Wie viele Plätze sind an diesem Tag vergeben? */
function belegt(array $d, string $datum): int {
    $n = 0;
    foreach ($d['anfragen'] as $a) {
        if (($a['datum'] ?? '') === $datum && ($a['status'] ?? 'offen') !== 'storniert') {
            $n += (int)($a['personen'] ?? 0);
        }
    }
    $n += (int)($d['manuell'][$datum] ?? 0);
    return max(0, $n);
}

/** Freie Plätze an diesem Tag. */
function frei(array $d, string $datum): int {
    return max(0, MAX_PER_DAY - belegt($d, $datum));
}

/** Belegte Plätze in einem Wochenend-Block.
 *
 * Von Hand geblockte Plätze gelten für den ganzen Tag und zählen
 * deshalb in beiden Blöcken mit: Wer den Raum vormittags für sich
 * hat, hat ihn nachmittags nicht automatisch frei.
 */
function block_belegt(array $d, string $datum, string $block, string $ausser = ''): int {
    $n = 0;
    foreach ($d['anfragen'] as $a) {
        if (($a['datum'] ?? '') !== $datum) { continue; }
        if (($a['status'] ?? 'offen') === 'storniert') { continue; }
        // Eine bestimmte Anfrage aussen vor lassen (sie zieht gerade um)
        if ($ausser !== '' && (string)($a['id'] ?? '') === $ausser) { continue; }

        /* Jede Anfrage an einem Wochenendtag gehoert in genau EIN
           Zeitfenster – andere Zeiten gibt es nicht. Steht in der
           Anfrage noch ein frei getippter Text aus der Zeit vor den
           Bloecken ("ab 11 Uhr", "15 bis 18 Uhr"), liest
           block_zuordnen() die gemeinte Session heraus. So sitzt
           jede Person in genau einem Fenster, nie in beiden und nie
           in keinem: die beiden Zahlen ergeben zusammen immer
           genau die Personen des Tages.                          */
        if (block_zuordnen((string)($a['wunschzeit'] ?? '')) !== $block) { continue; }

        $n += (int)($a['personen'] ?? 0);
    }
    /* Von Hand geblockt: einmal fuer den ganzen Tag (gilt in
       beiden Fenstern) und einmal nur fuer dieses Fenster. */
    $n += (int)($d['manuell'][$datum] ?? 0);
    $n += (int)($d['manuell_block'][$datum][$block] ?? 0);
    return max(0, $n);
}

/** Freie Plätze in einem Wochenend-Block. */
function block_frei(array $d, string $datum, string $block, string $ausser = ''): int {
    return max(0, MAX_PER_DAY - block_belegt($d, $datum, $block, $ausser));
}

/** Welche der beiden Sessions ist gemeint?
 *
 * Am Wochenende gibt es nur zwei feste Zeiten. Diese Funktion gibt
 * für JEDE Eingabe genau eine davon zurück – nie einen leeren Wert.
 * Damit kann keine Anfrage neben den Zahlen stehen.
 *
 * Erkannt wird:
 *   - der gespeicherte Text selbst ("15:00 – 18:00 Uhr")
 *   - frei getippte Zeiten aus der Zeit davor: "ab 11 Uhr",
 *     "15 bis 18 Uhr", "16.30", "um 12", "11-14"
 *   - Wörter wie "vormittags", "nachmittags", "abends"
 *
 * Maßgeblich ist die erste genannte Uhrzeit: bis 14 Uhr die erste
 * Session, ab 15 Uhr die zweite. Steht gar keine Zeit da, wird die
 * erste Session angenommen; die Übersicht zeigt solche Anfragen mit
 * ihrem Originaltext an, damit sie sich prüfen lassen.
 */
function block_zuordnen(string $wz): string {
    $erste  = WOCHENEND_BLOECKE[0];
    $zweite = WOCHENEND_BLOECKE[1] ?? WOCHENEND_BLOECKE[0];

    // 1. Der gespeicherte Text selbst – der Normalfall
    if (in_array($wz, WOCHENEND_BLOECKE, true)) { return $wz; }

    $t = mb_strtolower(trim($wz));
    if ($t === '') { return $erste; }

    /* 2. Erste Uhrzeit im Text. Gesucht wird eine Zahl, die als
          Stunde durchgeht (0–23) und nicht Teil einer längeren Zahl
          ist. "16.30" liefert 16, "11-14" liefert 11.            */
    if (preg_match_all('/\d{1,2}/', $t, $treffer)) {
        foreach ($treffer[0] as $zahl) {
            $h = (int)$zahl;
            if ($h >= 0 && $h <= 23) {
                return $h >= 15 ? $zweite : $erste;
            }
        }
    }

    /* 3. Ausgeschriebene Stunden. Geöffnet ist 11 bis 18 Uhr,
          deshalb ist jede davon eindeutig: "vier" kann nur 16 Uhr
          heißen, "halb vier" also 15:30 – zweite Session.       */
    $woerter = [
        'elf' => 11, 'zwölf' => 12, 'zwoelf' => 12, 'eins' => 13,
        'zwei' => 14, 'drei' => 15, 'vier' => 16, 'fünf' => 17,
        'fuenf' => 17, 'sechs' => 18,
    ];
    foreach ($woerter as $wort => $stunde) {
        if (mb_strpos($t, $wort) !== false) {
            return $stunde >= 15 ? $zweite : $erste;
        }
    }

    // 4. Keine Zahl – dann auf die Tageszeit hören
    foreach (['nachmittag', 'abend', 'spät', 'spaet'] as $w) {
        if (mb_strpos($t, $w) !== false) { return $zweite; }
    }

    // 5. Nichts Verwertbares: erste Session, sichtbar gekennzeichnet
    return $erste;
}

/** Steht in der Anfrage noch ein frei getippter Text statt einer
 *  der beiden Sessions? Dann zeigt die Übersicht ihn mit an.      */
function zeit_unklar(string $wz): bool {
    return !in_array($wz, WOCHENEND_BLOECKE, true);
}

/** Einmalige Bereinigung: alte Freitexte zu Sessions machen.
 *
 * Früher konnte man am Wochenende eine Wunschzeit frei eintippen
 * ("ab 11 Uhr"). Seit es die zwei festen Sessions gibt, passt das
 * nicht mehr. Diese Funktion schreibt bei jeder Wochenend-Anfrage
 * die zugehörige Session in die Daten und hebt den ursprünglich
 * getippten Text in "wunschzeit_alt" auf — damit nichts verloren
 * geht und sich in der Übersicht prüfen lässt, ob die Zuordnung
 * stimmt.
 *
 * Gibt zurück, wie viele Anfragen geändert wurden (0 = alles war
 * schon in Ordnung). Mehrfaches Aufrufen ändert nichts mehr.
 */
function zeitfenster_bereinigen(array &$d): int {
    $n = 0;
    foreach ($d['anfragen'] as $i => $a) {
        $datum = (string)($a['datum'] ?? '');
        $ts    = $datum !== '' ? strtotime($datum) : false;
        if ($ts === false) { continue; }
        // Nur Samstag und Sonntag haben Sessions
        if (!in_array((int)date('w', $ts), REQUEST_DAYS, true)) { continue; }

        $wz = (string)($a['wunschzeit'] ?? '');
        if (!zeit_unklar($wz)) { continue; }   // steht schon richtig da

        $d['anfragen'][$i]['wunschzeit'] = block_zuordnen($wz);
        // Den Originaltext nur beim ersten Mal sichern
        if (!array_key_exists('wunschzeit_alt', $a)) {
            $d['anfragen'][$i]['wunschzeit_alt'] = $wz;
        }
        $n++;
    }
    return $n;
}

/** Ist das ein Tag, an dem überhaupt gebucht werden kann? */
function buchbarer_tag(string $datum): bool {
    $ts = strtotime($datum);
    if ($ts === false) {
        return false;
    }
    $wt = (int)date('w', $ts);
    return isset(OPEN_HOURS[$wt]) || in_array($wt, REQUEST_DAYS, true);
}

/** Prüft ein Datum auf Format und erlaubten Zeitraum. */
function datum_gueltig(string $datum): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum)) {
        return false;
    }
    [$j, $m, $t] = array_map('intval', explode('-', $datum));
    if (!checkdate($m, $t, $j)) {
        return false;
    }
    $heute = strtotime('today');
    $ts    = strtotime($datum);
    return $ts >= $heute && $ts <= strtotime('+' . VORLAUF_TAGE . ' days', $heute);
}
