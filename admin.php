<?php
/* Übersicht aller Anfragen — nur für den Betreiber.
   Passwort steht in config.php.                        */

require __DIR__ . '/config.php';

session_start();

/* ── Anmeldung ── */
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: admin.php');
    exit;
}

if (!($_SESSION['auth'] ?? false)) {
    $fehler = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['pass'])) {
        if (hash_equals(ADMIN_PASS, (string)$_POST['pass'])) {
            session_regenerate_id(true);
            $_SESSION['auth'] = true;
            header('Location: admin.php');
            exit;
        }
        $fehler = 'Passwort stimmt nicht.';
        usleep(600000);                       // bremst Rateversuche
    }
    ?>
    <!DOCTYPE html><html lang="de"><head><meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Anmeldung – Tonflüstern</title>
    <link rel="icon" href="favicon.ico" sizes="any">
    <style>
      body{font-family:system-ui,sans-serif;background:#f4ece0;color:#291b0f;
           display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
      form{background:#ebe2d2;padding:2.5rem;border-left:3px solid #7a5230;max-width:340px;width:100%}
      h1{font-size:1.2rem;margin:0 0 1.5rem;font-weight:500}
      input{width:100%;padding:.7rem;border:1px solid rgba(122,82,48,.3);background:#fff;
            font-size:1rem;box-sizing:border-box;margin-bottom:1rem}
      button{width:100%;padding:.8rem;background:#a84c2a;color:#f4ece0;border:none;
             font-size:.8rem;letter-spacing:.15em;text-transform:uppercase;cursor:pointer}
      .err{color:#a84c2a;font-size:.85rem;margin-bottom:1rem}
    </style></head><body>
    <form method="post">
      <h1>Tonflüstern — Anfragen</h1>
      <?php if ($fehler !== ''): ?><p class="err"><?= htmlspecialchars($fehler) ?></p><?php endif; ?>
      <input type="password" name="pass" placeholder="Passwort" autofocus required>
      <button type="submit">Anmelden</button>
    </form></body></html>
    <?php
    exit;
}

/* ── Aktionen ── */
/* Eine Meldung aus der vorigen Aktion abholen. Sie wird in der
   Sitzung zwischengelagert, weil die Seite nach jeder Aktion neu
   geladen wird (siehe unten).                                  */
$hinweis = (string)($_SESSION['hinweis'] ?? '');
unset($_SESSION['hinweis']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
  try {

    // Anfrage bestätigen
    if (isset($_POST['bestaetigen'])) {
        $id = (string)$_POST['bestaetigen'];
        mit_sperre(function (array &$d) use ($id) {
            foreach ($d['anfragen'] as &$a) {
                if (($a['id'] ?? '') === $id) { $a['status'] = 'bestaetigt'; }
            }
        });
        $hinweis = 'Anfrage bestätigt. Schick der Kundin oder dem Kunden jetzt die Bestätigung.';
    }

    // Anfrage stornieren -> Plätze werden wieder frei
    /* ── Anfrage auf ein anderes Datum verschieben ──
       Der neue Tag muss buchbar sein UND genug Platz haben. Ohne
       diese Pruefung liesse sich eine Gruppe in einen vollen Tag
       schieben — und der waere dann ueberbucht, ohne dass es
       jemandem auffaellt. Die eigene Anfrage zaehlt beim Pruefen
       nicht mit, sonst blockierte sie sich selbst.            */
    if (isset($_POST['verschieben'])) {
        $id  = (string)$_POST['verschieben'];
        $neu = (string)($_POST['neues_datum'] ?? '');

        if ($neu === '') {
            $hinweis = 'Bitte zuerst ein Datum im Feld auswählen, dann auf Verschieben klicken.';
        } elseif (!datum_gueltig($neu)) {
            // Die Meldung wird beim Ausgeben maskiert ($e), hier also roh
            $hinweis = 'Das Datum ' . $neu . ' geht nicht — es muss zwischen heute und '
                     . date('d.m.Y', strtotime('+' . VORLAUF_TAGE . ' days')) . ' liegen.';
        } else {
            $ergebnis = mit_sperre(function (array &$d) use ($id, $neu) {
                $treffer = null;
                foreach ($d['anfragen'] as $i => $a) {
                    if (($a['id'] ?? '') === $id) { $treffer = $i; break; }
                }
                if ($treffer === null) {
                    return ['ok' => false, 'grund' => 'weg'];
                }
                $a = $d['anfragen'][$treffer];

                if (($a['datum'] ?? '') === $neu) {
                    return ['ok' => false, 'grund' => 'gleich'];
                }

                /* Platz am Zieltag pruefen. Stornierte zaehlen nicht,
                   und diese Anfrage selbst auch nicht — sie zieht ja um. */
                $belegt_neu = (int)($d['manuell'][$neu] ?? 0);
                foreach ($d['anfragen'] as $i => $b) {
                    if ($i === $treffer) continue;
                    if (($b['datum'] ?? '') !== $neu) continue;
                    if (($b['status'] ?? 'offen') === 'storniert') continue;
                    $belegt_neu += (int)($b['personen'] ?? 0);
                }
                $frei_neu = MAX_PER_DAY - $belegt_neu;
                $pers     = (int)($a['personen'] ?? 0);

                /* Am Wochenende haengen die Plaetze am Zeitfenster.
                   Stand die Anfrage schon am Wochenende, gilt ihre
                   Session weiter — wer vormittags wollte, soll nicht
                   stillschweigend auf den Nachmittag wandern. Kam
                   sie von einem Werktag, hatte sie noch keine; dann
                   wird die mit dem meisten Platz genommen und in der
                   Meldung genannt.                                */
                $anfrage_ziel = in_array((int)date('w', strtotime($neu)), REQUEST_DAYS, true);
                $block_neu    = null;
                $zugeteilt    = false;

                if ($anfrage_ziel) {
                    /* Welche Session gilt nach dem Umzug?

                       1. Steht in der Anfrage schon ausdruecklich
                          eine der beiden, bleibt genau die — eine
                          getroffene Wahl wird nicht stillschweigend
                          umgeworfen.
                       2. Sonst, wenn die Anfrage vom Wochenende
                          kommt: aus ihrem Text gelesen.
                       3. Sonst (sie kam von einem Werktag und hatte
                          nie eine): die mit dem meisten Platz, und
                          das steht dann in der Meldung.           */
                    $hat    = (string)($a['wunschzeit'] ?? '');
                    $von_we = in_array((int)date('w', strtotime((string)($a['datum'] ?? 'now'))),
                                       REQUEST_DAYS, true);
                    if (in_array($hat, WOCHENEND_BLOECKE, true)) {
                        $kandidaten = [$hat];
                        $zugeteilt  = false;
                    } elseif ($von_we) {
                        $kandidaten = [block_zuordnen($hat)];
                        $zugeteilt  = false;
                    } else {
                        $kandidaten = WOCHENEND_BLOECKE;
                        $zugeteilt  = true;
                    }
                    $bestes      = null;
                    $bestes_frei = -1;
                    foreach ($kandidaten as $blk) {
                        $f = block_frei($d, $neu, $blk, $id);
                        if ($f > $bestes_frei) { $bestes_frei = $f; $bestes = $blk; }
                    }
                    if ($pers > $bestes_frei) {
                        return ['ok' => false, 'grund' => 'voll', 'block' => true,
                                'fenster' => $bestes, 'frei' => max(0, $bestes_frei)];
                    }
                    $block_neu = $bestes;
                } elseif ($pers > $frei_neu) {
                    return ['ok' => false, 'grund' => 'voll', 'frei' => max(0, $frei_neu)];
                }

                /* Die Uhrzeit haengt am Wochentag: An festen Tagen gilt
                   die Oeffnungszeit, am Wochenende laeuft es auf Anfrage.
                   Wandert eine Anfrage vom Wochenende auf einen Werktag,
                   passt die alte Wunschzeit nicht mehr — sie bleibt aber
                   als Notiz erhalten, statt verloren zu gehen. */
                $wt   = (int)date('w', strtotime($neu));
                $alt  = (string)($a['datum'] ?? '');
                $d['anfragen'][$treffer]['datum'] = $neu;
                $d['anfragen'][$treffer]['zeit']  = OPEN_HOURS[$wt] ?? 'Auf Anfrage';
                /* Ruhetag? Dann ist das eine Ausnahme und wird so
                   gekennzeichnet. Ueber die Website bleibt der Tag zu. */
                $d['anfragen'][$treffer]['ausnahme'] = !buchbarer_tag($neu);

                // Am Wochenende das ermittelte Zeitfenster festhalten
                if ($block_neu !== null) {
                    $d['anfragen'][$treffer]['wunschzeit'] = $block_neu;
                }

                if (isset(OPEN_HOURS[$wt]) && ($a['wunschzeit'] ?? '') !== '') {
                    $notiz = 'Zeitfenster vom ursprünglichen Termin: ' . $a['wunschzeit'];
                    $bisher = (string)($a['nachricht'] ?? '');
                    $d['anfragen'][$treffer]['nachricht'] =
                        $bisher === '' ? $notiz : $bisher . "\n" . $notiz;
                    $d['anfragen'][$treffer]['wunschzeit'] = '';
                }

                /* Jede Verschiebung anhaengen, nicht die vorige
                   ueberschreiben — sonst waere nach der zweiten nicht
                   mehr zu sehen, wo der Termin urspruenglich lag. */
                $verlauf = $a['verschoben'] ?? [];
                if (!is_array($verlauf)) { $verlauf = []; }
                $verlauf[] = $alt;
                $d['anfragen'][$treffer]['verschoben'] = $verlauf;
                unset($d['anfragen'][$treffer]['verschoben_von']);
                return ['ok' => true, 'von' => $alt,
                        'fenster' => $zugeteilt ? $block_neu : null];
            });

            if ($ergebnis['ok']) {
                $hinweis = 'Anfrage verschoben: '
                    . date('d.m.Y', strtotime($ergebnis['von'])) . ' → '
                    . date('d.m.Y', strtotime($neu))
                    . (!buchbarer_tag($neu)
                        ? ' — das ist ein Ruhetag, der Eintrag ist als Ausnahme vermerkt.'
                        : '.')
                    . (!empty($ergebnis['fenster'])
                        ? ' Zeitfenster „' . $ergebnis['fenster'] . '“ eingetragen —'
                          . ' bitte prüfen und gegebenenfalls über Bearbeiten ändern.'
                        : '')
                    . ' Bitte gib den Gästen Bescheid.';
            } elseif ($ergebnis['grund'] === 'voll') {
                $hinweis = !empty($ergebnis['block'])
                    ? 'Verschieben nicht möglich — am '
                      . date('d.m.Y', strtotime($neu)) . ' sind im Zeitfenster „'
                      . $ergebnis['fenster'] . '“ nur noch ' . $ergebnis['frei']
                      . ' Plätze frei. Ändere das Zeitfenster über Bearbeiten'
                      . ' oder wähle einen anderen Tag.'
                    : 'Verschieben nicht möglich — am '
                      . date('d.m.Y', strtotime($neu)) . ' sind nur noch '
                      . $ergebnis['frei'] . ' Plätze frei.';
            } elseif ($ergebnis['grund'] === 'gleich') {
                $hinweis = 'Die Anfrage steht schon auf dem '
                    . date('d.m.Y', strtotime($neu))
                    . ' — wähle ein anderes Datum, um sie erneut zu verschieben.';
            } else {
                $hinweis = 'Die Anfrage wurde nicht gefunden.';
            }
        }
    }

    if (isset($_POST['bw_frei'])) {
        $id = (string)$_POST['bw_frei'];
        mit_sperre(function (array &$d) use ($id) {
            foreach ($d['bewertungen'] as &$b) {
                if (($b['id'] ?? '') === $id) { $b['status'] = 'frei'; }
            }
        });
        $hinweis = 'Bewertung freigegeben — sie steht jetzt auf der Website.';
    }
    if (isset($_POST['bw_zurueck'])) {
        $id = (string)$_POST['bw_zurueck'];
        mit_sperre(function (array &$d) use ($id) {
            foreach ($d['bewertungen'] as &$b) {
                if (($b['id'] ?? '') === $id) { $b['status'] = 'neu'; }
            }
        });
        $hinweis = 'Bewertung von der Website genommen.';
    }
    if (isset($_POST['bw_loeschen'])) {
        $id = (string)$_POST['bw_loeschen'];
        mit_sperre(function (array &$d) use ($id) {
            $d['bewertungen'] = array_values(array_filter(
                $d['bewertungen'],
                fn($b) => ($b['id'] ?? '') !== $id
            ));
        });
        $hinweis = 'Bewertung gelöscht.';
    }

    if (isset($_POST['stornieren'])) {
        $id = (string)$_POST['stornieren'];
        mit_sperre(function (array &$d) use ($id) {
            foreach ($d['anfragen'] as &$a) {
                if (($a['id'] ?? '') === $id) { $a['status'] = 'storniert'; }
            }
        });
        $hinweis = 'Anfrage storniert — die Plätze sind wieder frei.';
    }

    // Stornierung rückgängig
    if (isset($_POST['aktivieren'])) {
        $id = (string)$_POST['aktivieren'];
        mit_sperre(function (array &$d) use ($id) {
            foreach ($d['anfragen'] as &$a) {
                if (($a['id'] ?? '') === $id) { $a['status'] = 'offen'; }
            }
        });
        $hinweis = 'Anfrage wieder aktiv.';
    }

    // Anfrage endgültig löschen
    if (isset($_POST['loeschen'])) {
        $id = (string)$_POST['loeschen'];
        mit_sperre(function (array &$d) use ($id) {
            $d['anfragen'] = array_values(array_filter(
                $d['anfragen'],
                fn($a) => ($a['id'] ?? '') !== $id
            ));
        });
        $hinweis = 'Anfrage gelöscht.';
    }

    /* ── Anfrage bearbeiten ──
       Alles ausser Datum und Status laesst sich hier aendern. Das
       Datum hat mit "Verschieben" eine eigene Bedienung, weil dabei
       der Platz am Zieltag geprueft werden muss; den Status setzen
       die Knoepfe daneben.

       Geprueft wird wie beim Formular auf der Website: Name, E-Mail
       und Angebot muessen stimmen, und die Personenzahl darf den Tag
       nicht ueberbuchen. Schlaegt eine Pruefung fehl, wird nichts
       gespeichert — das Eingetippte bleibt aber in der Sitzung
       liegen und steht nach dem Neuladen wieder im Formular. Sonst
       waere bei einem Tippfehler in der E-Mail die ganze Eingabe
       verloren.                                                  */
    if (isset($_POST['bearbeiten'])) {
        $id = (string)$_POST['bearbeiten'];

        $f = static function (string $n, int $max): string {
            $v = str_replace(["\r", "\0"], '', (string)($_POST[$n] ?? ''));
            return mb_substr(trim($v), 0, $max);
        };

        $neu = [
            'personen'    => (int)($_POST['b_personen'] ?? 0),
            'angebot'     => $f('b_angebot', 60),
            'name'        => $f('b_name', 100),
            'email'       => $f('b_email', 150),
            'telefon'     => $f('b_telefon', 60),
            'anlass'      => $f('b_anlass', 60),
            'anlass_text' => $f('b_anlass_text', 80),
            'wunschzeit'  => $f('b_wunschzeit', 60),
            'nachricht'   => $f('b_nachricht', 2000),
        ];

        $problem = '';
        if (mb_strlen($neu['name']) < 2) {
            $problem = 'Der Name fehlt oder ist zu kurz.';
        } elseif ($neu['email'] !== '' && !filter_var($neu['email'], FILTER_VALIDATE_EMAIL)) {
            /* Leer ist erlaubt: Buchungen vom Telefon haben oft nur
               eine Rufnummer. Steht aber etwas drin, muss es passen. */
            $problem = 'Die E-Mail-Adresse „' . $neu['email'] . '" sieht nicht richtig aus.'
                     . ' Du kannst das Feld auch leer lassen.';
        } elseif (!in_array($neu['angebot'], ANGEBOTE, true)) {
            $problem = 'Bitte ein Angebot auswählen.';
        } elseif ($neu['personen'] < 1 || $neu['personen'] > MAX_PER_DAY) {
            $problem = 'Die Personenzahl muss zwischen 1 und ' . MAX_PER_DAY . ' liegen.';
        }
        /* Der Anlass wird erst weiter unten geprueft, in der Sperre:
           Dort ist bekannt, was bei dieser Anfrage gespeichert ist.
           Wird ein Anlass spaeter aus der Liste genommen, sollen
           aeltere Anfragen damit trotzdem bearbeitbar bleiben — sonst
           liesse sich bei ihnen gar nichts mehr aendern. */

        if ($problem !== '') {
            $hinweis = $problem . ' Es wurde nichts geändert — deine Eingaben stehen weiter im Formular.';
            $_SESSION['bearb_id']    = $id;
            $_SESSION['bearb_werte'] = $neu;
        } else {
            $ergebnis = mit_sperre(function (array &$d) use ($id, $neu) {
                $treffer = null;
                foreach ($d['anfragen'] as $i => $a) {
                    if (($a['id'] ?? '') === $id) { $treffer = $i; break; }
                }
                if ($treffer === null) { return ['ok' => false, 'grund' => 'weg']; }

                $a     = $d['anfragen'][$treffer];
                $datum = (string)($a['datum'] ?? '');

                /* Am Wochenende gibt es nur die zwei Sessions —
                   etwas anderes kann hier nicht gespeichert werden.
                   Das Auswahlfeld bietet auch nichts anderes an;
                   die Pruefung faengt ab, was daran vorbei kaeme. */
                if (in_array((int)date('w', strtotime($datum)), REQUEST_DAYS, true)
                    && !in_array($neu['wunschzeit'], WOCHENEND_BLOECKE, true)) {
                    return ['ok' => false, 'grund' => 'fenster'];
                }

                /* Anlass: aus der Liste — oder der, der ohnehin schon
                   dort steht. So bleibt eine Anfrage bearbeitbar, deren
                   Anlass es inzwischen nicht mehr gibt. */
                if ($neu['anlass'] !== ''
                    && !in_array($neu['anlass'], ANLAESSE, true)
                    && $neu['anlass'] !== (string)($a['anlass'] ?? '')) {
                    return ['ok' => false, 'grund' => 'anlass'];
                }

                /* Mehr Personen als frei sind? Dann waere der Tag
                   ueberbucht. Die Anfrage selbst zaehlt beim Rechnen
                   nicht mit, sonst blockierte sie sich selbst.
                   Bei stornierten Anfragen ist das egal — die
                   belegen ohnehin keinen Platz. */
                $anfrage_tag = in_array((int)date('w', strtotime($datum)), REQUEST_DAYS, true);
                if (($a['status'] ?? 'offen') !== 'storniert') {
                    /* Am Wochenende zaehlt das gewaehlte Zeitfenster,
                       sonst der ganze Tag. Diese Anfrage selbst bleibt
                       aussen vor — sie zaehlt sich sonst selbst mit. */
                    if ($anfrage_tag) {
                        $noch = block_frei($d, $datum, $neu['wunschzeit'], $id);
                    } else {
                        $sonst = (int)($d['manuell'][$datum] ?? 0);
                        foreach ($d['anfragen'] as $i => $b) {
                            if ($i === $treffer) { continue; }
                            if (($b['datum'] ?? '') !== $datum) { continue; }
                            if (($b['status'] ?? 'offen') === 'storniert') { continue; }
                            $sonst += (int)($b['personen'] ?? 0);
                        }
                        $noch = MAX_PER_DAY - $sonst;
                    }
                    if ($neu['personen'] > $noch) {
                        return ['ok' => false, 'grund' => 'voll',
                                'block' => $anfrage_tag,
                                'frei' => max(0, $noch)];
                    }
                }

                /* Festhalten, was sich geaendert hat — damit spaeter
                   nachvollziehbar bleibt, was von Hand angepasst wurde
                   und was so aus dem Formular kam. */
                $geaendert = [];
                foreach ($neu as $k => $v) {
                    $vorher = $a[$k] ?? ($k === 'personen' ? 0 : '');
                    if ((string)$vorher !== (string)$v) { $geaendert[] = $k; }
                    $d['anfragen'][$treffer][$k] = $v;
                }
                /* Mit dem Speichern ist die Session bestaetigt — der
                   Hinweis auf den alten Freitext darf verschwinden.
                   Erst hier, damit ein abgebrochener Versuch ihn
                   nicht stillschweigend entfernt. */
                unset($d['anfragen'][$treffer]['wunschzeit_alt']);

                if ($geaendert) {
                    $verlauf = $a['bearbeitet'] ?? [];
                    if (!is_array($verlauf)) { $verlauf = []; }
                    $verlauf[] = ['zeit' => date('Y-m-d H:i:s'), 'felder' => $geaendert];
                    $d['anfragen'][$treffer]['bearbeitet'] = $verlauf;
                }
                return ['ok' => true, 'anzahl' => count($geaendert)];
            });

            if (!empty($ergebnis['ok'])) {
                unset($_SESSION['bearb_id'], $_SESSION['bearb_werte']);
                $hinweis = $ergebnis['anzahl'] === 0
                    ? 'Es gab nichts zu ändern — es steht schon alles so da.'
                    : 'Änderungen gespeichert. Denk daran, den Gästen Bescheid zu geben,'
                      . ' wenn es sie betrifft.';
            } elseif (($ergebnis['grund'] ?? '') === 'fenster') {
                $hinweis = 'Am Wochenende gibt es nur die beiden Sessions'
                         . ' — bitte eine davon auswählen.'
                         . ' Es wurde nichts geändert.';
                $_SESSION['bearb_id']    = $id;
                $_SESSION['bearb_werte'] = $neu;
            } elseif (($ergebnis['grund'] ?? '') === 'anlass') {
                $hinweis = 'Diesen Anlass gibt es nicht. Es wurde nichts geändert.';
                $_SESSION['bearb_id']    = $id;
                $_SESSION['bearb_werte'] = $neu;
            } elseif (($ergebnis['grund'] ?? '') === 'voll') {
                $hinweis = !empty($ergebnis['block'])
                    ? 'So viele Personen passen in dieses Zeitfenster nicht mehr —'
                      . ' frei sind dort noch ' . $ergebnis['frei']
                      . '. Es wurde nichts geändert.'
                    : 'So viele Personen passen an diesem Tag nicht mehr —'
                      . ' frei sind noch ' . $ergebnis['frei']
                      . '. Es wurde nichts geändert.';
                $_SESSION['bearb_id']    = $id;
                $_SESSION['bearb_werte'] = $neu;
            } else {
                $hinweis = 'Die Anfrage wurde nicht gefunden.';
            }
        }
    }

    /* ── Wochenend-Anfragen anhalten oder wieder freigeben ──
       Samstag und Sonntag laufen auf Anfrage. Sind genug Anfragen
       da, laesst sich hier alles Weitere abstellen, ohne jeden
       einzelnen Tag von Hand blocken zu muessen. Bereits
       eingegangene Anfragen bleiben davon unberuehrt.           */
    if (isset($_POST['wochenende'])) {
        $zu = $_POST['wochenende'] === 'zu';
        mit_sperre(function (array &$d) use ($zu) {
            $d['wochenende_zu'] = $zu;
        });
        $hinweis = $zu
            ? 'Wochenend-Anfragen sind gestoppt. Samstag und Sonntag lassen sich'
              . ' auf der Website nicht mehr anfragen. Schon eingegangene Anfragen'
              . ' bleiben, wie sie sind.'
            : 'Wochenend-Anfragen sind wieder möglich.';
    }

    /* ── Einen einzelnen Wochenendtag stoppen ──
       Fuer den haeufigen Fall: Ein Samstag ist voll, der naechste
       aber noch frei. Der Schalter oben wuerde alle Wochenenden
       zumachen; hier geht es nur um diesen einen Tag.
       Vergangene Eintraege werden beim Speichern mit aufgeraeumt —
       sie haetten ohnehin keine Wirkung mehr.                    */
    if (isset($_POST['wo_tag_stopp'])) {
        $tag = (string)($_POST['wo_tag'] ?? '');
        $wt  = $tag !== '' ? (int)date('w', strtotime($tag)) : -1;

        if ($tag === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tag)) {
            $hinweis = 'Bitte zuerst ein Datum auswählen, dann auf Stoppen klicken.';
        } elseif ($tag < date('Y-m-d')) {
            $hinweis = 'Dieser Tag liegt in der Vergangenheit — da kommt ohnehin nichts mehr.';
        } elseif (!in_array($wt, REQUEST_DAYS, true)) {
            $hinweis = 'Das ist kein Samstag oder Sonntag. Mittwoch bis Freitag machst du'
                     . ' mit „Plätze von Hand blocken“ weiter unten zu.';
        } else {
            mit_sperre(function (array &$d) use ($tag) {
                $liste = $d['wochenende_tage'] ?? [];
                $liste[] = $tag;
                // doppelte und vergangene Eintraege aussortieren
                $liste = array_values(array_unique(array_filter(
                    $liste, fn($t) => $t >= date('Y-m-d')
                )));
                sort($liste);
                $d['wochenende_tage'] = $liste;
            });
            $hinweis = 'Für ' . date('d.m.Y', strtotime($tag))
                     . ' werden keine Anfragen mehr angenommen.'
                     . ' Die übrigen Wochenendtage bleiben offen.';
        }
    }

    if (isset($_POST['wo_tag_frei'])) {
        $tag = (string)$_POST['wo_tag_frei'];
        mit_sperre(function (array &$d) use ($tag) {
            $liste = $d['wochenende_tage'] ?? [];
            $liste = array_values(array_filter(
                $liste, fn($t) => $t !== $tag && $t >= date('Y-m-d')
            ));
            $d['wochenende_tage'] = $liste;
        });
        $hinweis = date('d.m.Y', strtotime($tag)) . ' ist wieder anfragbar.';
    }

    /* ── Buchung von Hand eintragen ──
       Fuer alles, was nicht ueber die Website kam: am Telefon, per
       E-Mail oder direkt im Laden. Der Eintrag landet in derselben
       Liste wie die Anfragen von der Website und laesst sich danach
       genauso bearbeiten, verschieben und stornieren. Er zaehlt
       auch bei den freien Plaetzen mit — sonst liesse sich ein Tag
       doppelt vergeben.

       Eine E-Mail-Adresse ist hier nicht Pflicht: Wer am Telefon
       bucht, gibt oft nur eine Nummer.                          */
    if (isset($_POST['hand_buchen'])) {
        $f = static function (string $n, int $max): string {
            $v = str_replace(["\r", "\0"], '', (string)($_POST[$n] ?? ''));
            return mb_substr(trim($v), 0, $max);
        };

        $h = [
            'datum'       => $f('h_datum', 10),
            'personen'    => (int)($_POST['h_personen'] ?? 0),
            'angebot'     => $f('h_angebot', 60),
            'name'        => $f('h_name', 100),
            'email'       => $f('h_email', 150),
            'telefon'     => $f('h_telefon', 60),
            'anlass'      => $f('h_anlass', 60),
            'anlass_text' => $f('h_anlass_text', 80),
            'wunschzeit'  => $f('h_wunschzeit', 60),
            'nachricht'   => $f('h_nachricht', 2000),
            'status'      => $f('h_status', 20) === 'offen' ? 'offen' : 'bestaetigt',
            /* Ausnahme an einem Ruhetag — etwa ein Event, eine
               Schulklasse oder Babyschalen an einem Dienstag. Nur von
               Hand moeglich; ueber die Website bleibt der Tag zu. */
            'ausnahme'    => isset($_POST['h_ausnahme']),
        ];

        $problem = '';
        if ($h['datum'] === '' || !datum_gueltig($h['datum'])) {
            $problem = 'Bitte ein Datum zwischen heute und '
                     . date('d.m.Y', strtotime('+' . VORLAUF_TAGE . ' days')) . ' wählen.';
        } elseif (!buchbarer_tag($h['datum']) && !$h['ausnahme']) {
            $problem = 'An diesem Wochentag ist geschlossen. Setze den Haken bei'
                     . ' „Ausnahme“, wenn du trotzdem eintragen willst.';
        } elseif (mb_strlen($h['name']) < 2) {
            $problem = 'Bitte einen Namen eintragen.';
        } elseif ($h['email'] !== '' && !filter_var($h['email'], FILTER_VALIDATE_EMAIL)) {
            $problem = 'Die E-Mail-Adresse „' . $h['email'] . '" sieht nicht richtig aus.'
                     . ' Du kannst das Feld auch leer lassen.';
        } elseif (!in_array($h['angebot'], ANGEBOTE, true)) {
            $problem = 'Bitte ein Angebot auswählen.';
        } elseif ($h['anlass'] !== '' && !in_array($h['anlass'], ANLAESSE, true)) {
            $problem = 'Diesen Anlass gibt es nicht.';
        } elseif ($h['personen'] < 1 || $h['personen'] > MAX_PER_DAY) {
            $problem = 'Die Personenzahl muss zwischen 1 und ' . MAX_PER_DAY . ' liegen.';
        } elseif ($h['datum'] !== ''
                  && in_array((int)date('w', strtotime($h['datum'])), REQUEST_DAYS, true)
                  && !in_array($h['wunschzeit'], WOCHENEND_BLOECKE, true)) {
            /* Gilt auch mit gesetztem Haken: Die Ausnahme betrifft
               Ruhetage, nicht das Wochenende. Ohne Zeitfenster
               zaehlte die Buchung in keinem Fenster mit. */
            /* Am Wochenende haengen die Plaetze am Zeitfenster —
               ohne eines liesse sich nicht rechnen, wie voll es ist. */
            $problem = 'Am Wochenende gehört ein Zeitfenster dazu. Bitte wähle eines aus.';
        }

        if ($problem !== '') {
            $hinweis = $problem . ' Es wurde nichts eingetragen —'
                     . ' deine Eingaben stehen weiter im Formular.';
            $_SESSION['hand_werte'] = $h;
        } else {
            $ergebnis = mit_sperre(function (array &$d) use ($h) {
                // Platz am Tag pruefen, damit nichts doppelt vergeben wird
                $belegt_tag = (int)($d['manuell'][$h['datum']] ?? 0);
                foreach ($d['anfragen'] as $b) {
                    if (($b['datum'] ?? '') !== $h['datum']) { continue; }
                    if (($b['status'] ?? 'offen') === 'storniert') { continue; }
                    $belegt_tag += (int)($b['personen'] ?? 0);
                }
                /* Am Wochenende zaehlt das gewaehlte Zeitfenster,
                   sonst der ganze Tag. */
                $anfrage_tag = in_array((int)date('w', strtotime($h['datum'])), REQUEST_DAYS, true);
                $frei_tag = $anfrage_tag
                    ? block_frei($d, $h['datum'], $h['wunschzeit'])
                    : MAX_PER_DAY - $belegt_tag;
                if ($h['personen'] > $frei_tag) {
                    return ['ok' => false, 'frei' => max(0, $frei_tag),
                            'block' => $anfrage_tag];
                }

                $wt = (int)date('w', strtotime($h['datum']));
                $d['anfragen'][] = [
                    'id'          => bin2hex(random_bytes(8)),
                    'datum'       => $h['datum'],
                    'angebot'     => $h['angebot'],
                    'personen'    => $h['personen'],
                    'name'        => $h['name'],
                    'email'       => $h['email'],
                    'telefon'     => $h['telefon'],
                    'nachricht'   => $h['nachricht'],
                    'zeit'        => OPEN_HOURS[$wt] ?? 'Auf Anfrage',
                    'wunschzeit'  => $h['wunschzeit'],
                    'anlass'      => $h['anlass'],
                    'anlass_text' => $h['anlass_text'],
                    'status'      => $h['status'],
                    'erstellt'    => date('Y-m-d H:i:s'),
                    // Woher der Eintrag stammt — in der Liste als Merkmal sichtbar
                    'quelle'      => 'hand',
                    // Ausnahme an einem Ruhetag? Steht in der Zeile dabei.
                    'ausnahme'    => !buchbarer_tag($h['datum']),
                ];
                return ['ok' => true, 'frei' => $frei_tag - $h['personen']];
            });

            if (!empty($ergebnis['ok'])) {
                unset($_SESSION['hand_werte']);
                $wochenende_tag = in_array((int)date('w', strtotime($h['datum'])), REQUEST_DAYS, true);
                $hinweis = 'Buchung eingetragen: ' . $h['name'] . ', '
                         . $h['personen'] . ' '
                         . ($h['personen'] === 1 ? 'Person' : 'Personen') . ' am '
                         . date('d.m.Y', strtotime($h['datum']))
                         . ($wochenende_tag
                             ? ', ' . $h['wunschzeit'] . '. In dieser Session sind noch '
                               . $ergebnis['frei'] . ' Plätze frei.'
                             : '. An dem Tag sind noch ' . $ergebnis['frei'] . ' Plätze frei.');
            } else {
                $hinweis = !empty($ergebnis['block'])
                    ? 'Das passt nicht mehr — am '
                      . date('d.m.Y', strtotime($h['datum']))
                      . ' sind im Zeitfenster „' . $h['wunschzeit'] . '“ nur noch '
                      . $ergebnis['frei'] . ' Plätze frei. Es wurde nichts eingetragen.'
                    : 'Das passt nicht mehr — am '
                      . date('d.m.Y', strtotime($h['datum'])) . ' sind nur noch '
                      . $ergebnis['frei'] . ' Plätze frei. Es wurde nichts eingetragen.';
                $_SESSION['hand_werte'] = $h;
            }
        }
    }

    // Plätze von Hand blocken (z.B. telefonische Buchung)
    if (isset($_POST['manuell_datum'])) {
        $datum  = (string)$_POST['manuell_datum'];
        $anzahl = (int)($_POST['manuell_anzahl'] ?? 0);
        // Nur die beiden bekannten Werte annehmen, sonst entscheidet
        // wie bisher die Anzahl.
        $art    = in_array($_POST['manuell_art'] ?? '', ['zu', 'voll'], true)
                  ? (string)$_POST['manuell_art'] : '';
        /* Am Wochenende laesst sich ein einzelnes Zeitfenster
           blocken, statt gleich den ganzen Tag. Leer heisst: gilt
           fuer den ganzen Tag, wie bisher. */
        $m_block = (string)($_POST['manuell_block'] ?? '');
        $wt_m    = $datum !== '' ? (int)date('w', strtotime($datum)) : -1;

        if (!datum_gueltig($datum)) {
            $hinweis = 'Das Datum war ungültig.';
        } elseif ($m_block !== '' && !in_array($m_block, WOCHENEND_BLOECKE, true)) {
            $hinweis = 'Dieses Zeitfenster gibt es nicht.';
        } elseif ($m_block !== '' && !in_array($wt_m, REQUEST_DAYS, true)) {
            $hinweis = 'Zeitfenster gibt es nur am Wochenende. Für Mittwoch bis Freitag'
                     . ' lass das Feld auf „ganzer Tag“.';
        } else {
            mit_sperre(function (array &$d) use ($datum, $anzahl, $art, $m_block) {
                if ($m_block !== '') {
                    /* Nur dieses Zeitfenster. Der Tageseintrag bleibt
                       unberuehrt — beides laesst sich kombinieren. */
                    if ($anzahl > 0) {
                        $d['manuell_block'][$datum][$m_block] = min($anzahl, MAX_PER_DAY);
                    } else {
                        unset($d['manuell_block'][$datum][$m_block]);
                        if (empty($d['manuell_block'][$datum])) {
                            unset($d['manuell_block'][$datum]);
                        }
                    }
                } elseif ($anzahl > 0) {
                    $d['manuell'][$datum] = min($anzahl, MAX_PER_DAY);
                    if ($art !== '') {
                        $d['manuell_art'][$datum] = $art;
                    } else {
                        unset($d['manuell_art'][$datum]);
                    }
                } else {
                    unset($d['manuell'][$datum], $d['manuell_art'][$datum]);
                }
            });

            $wo = $m_block !== '' ? ' im Zeitfenster „' . $m_block . '“' : '';
            if ($anzahl <= 0) {
                $wort = 'entfernt';
            } elseif ($m_block !== '') {
                $wort = 'gespeichert';
            } else {
                $wort = $art === 'voll' ? 'gespeichert — der Tag erscheint als ausgebucht'
                      : ($art === 'zu'   ? 'gespeichert — der Tag erscheint als geschlossen'
                      : 'gespeichert');
            }
            $hinweis = 'Handeintrag für ' . date('d.m.Y', strtotime($datum))
                     . $wo . ' ' . $wort . '.';
        }
    }

  } catch (Throwable $ex) {
      error_log('Tonfluestern Admin: ' . $ex->getMessage());
      $hinweis = 'Die Änderung konnte nicht gespeichert werden: ' . $ex->getMessage()
               . '. Es wurde nichts überschrieben.';
  }

  /* Nach der Aktion einmal neu laden lassen, statt die Antwort
     direkt auf das Formular zu schicken.

     Das hat zwei Gruende. Erstens fragt der Browser beim
     Aktualisieren sonst "Formular erneut senden?" und fuehrt die
     Aktion womoeglich ein zweites Mal aus. Zweitens behalten
     Browser die zuletzt eingetippten Feldinhalte bei, wenn eine
     Seite als Antwort auf ein Formular kommt — im Datumsfeld stand
     dann weiter der alte Wert.

     Die Weiterleitung ist aber nur eine Bequemlichkeit, keine
     Bedingung. Hat der Server vorher schon irgendetwas
     ausgegeben — eine Warnung genuegt —, laesst sie sich nicht
     mehr schicken. Frueher kam dann eine leere Seite, und es sah
     aus, als ginge gar nichts mehr. Deshalb wird hier geprueft:
     geht es nicht, wird die Seite einfach normal aufgebaut. Die
     Aktion ist zu diesem Zeitpunkt laengst ausgefuehrt.        */
  if (!headers_sent()) {
      $_SESSION['hinweis'] = $hinweis;
      header('Location: admin.php');
      exit;
  }
  // sonst: weiter unten normal anzeigen, mit der Meldung von oben
}

/* ── Alte Freitexte einmalig zu Sessions machen ──
   Am Wochenende gibt es nur die zwei festen Sessions. Anfragen aus
   der Zeit davor tragen noch eine frei getippte Wunschzeit; die
   wird hier in die passende Session umgeschrieben, der Originaltext
   bleibt daneben stehen. Danach sitzt jede Person in genau einem
   Fenster und die Zahlen gehen auf. Laeuft nur, solange es noch
   etwas zu bereinigen gibt. */
$bereinigt = 0;
try {
    $bereinigt = (int)mit_sperre(function (array &$d) {
        return zeitfenster_bereinigen($d);
    });
} catch (Throwable $ex) {
    $bereinigt = 0;   // Misslingt es, bleibt alles wie es war
}

/* ── Daten aufbereiten ── */
$d     = daten_laden_sicher();

/* Hat das Bearbeiten nicht geklappt, liegen die eingetippten Werte
   noch in der Sitzung. Sie werden gleich wieder ins Formular
   gesetzt und das Formular dieser Anfrage wird aufgeklappt
   dargestellt — sonst muesste alles noch einmal getippt werden. */
$bearb_id    = (string)($_SESSION['bearb_id'] ?? '');
$bearb_werte = (array)($_SESSION['bearb_werte'] ?? []);
unset($_SESSION['bearb_id'], $_SESSION['bearb_werte']);

/* Dasselbe fuer das Formular "Buchung von Hand": Bei einem Fehler
   bleiben die Eingaben erhalten und das Formular steht offen. */
$hand_werte = (array)($_SESSION['hand_werte'] ?? []);
unset($_SESSION['hand_werte']);
$hand_auf   = $hand_werte !== [];
$hw = function (string $k, $std = '') use ($hand_werte) { return $hand_werte[$k] ?? $std; };
$heute = date('Y-m-d');

$offene = array_filter($d['anfragen'], fn($a) => ($a['datum'] ?? '') >= $heute);
usort($offene, fn($x, $y) => [$x['datum'] ?? '', $x['erstellt'] ?? ''] <=> [$y['datum'] ?? '', $y['erstellt'] ?? '']);

$vergangen = array_filter($d['anfragen'], fn($a) => ($a['datum'] ?? '') < $heute);
// neueste zuerst — wonach gesucht wird, liegt meistens kurz zurueck
usort($vergangen, fn($x, $y) => [$y['datum'] ?? '', $y['erstellt'] ?? '']
                            <=> [$x['datum'] ?? '', $x['erstellt'] ?? '']);

// nach Tagen gruppieren
$tage = [];
foreach ($offene as $a) {
    $tage[$a['datum']][] = $a;
}
foreach (array_keys($d['manuell']) as $datum) {
    if ($datum >= $heute && !isset($tage[$datum])) {
        $tage[$datum] = [];
    }
}
ksort($tage);

$wt_namen = ['Sonntag','Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag'];

// Abo-Adresse fuer den Kalender zusammenbauen
$schema  = (($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['SERVER_PORT'] ?? '') == 443) ? 'https' : 'http';
$host    = $_SERVER['HTTP_HOST'] ?? 'tonfluestern.de';
$basis   = rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '')), '/\\');
$kal_url = $schema . '://' . $host . $basis . '/kalender.php?key=' . KALENDER_KEY;
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

/**
 * Baut die Adresse, mit der sich eine Anfrage sofort in den Google
 * Kalender eintragen laesst.
 *
 * Das Abo (siehe unten) holt Google nur alle paar Stunden ab. Wer
 * einen Termin sofort im Kalender haben will, oeffnet damit die
 * fertig ausgefuellte Eingabemaske und muss nur noch speichern.
 *
 * An festen Tagen wird die Oeffnungszeit als Zeitfenster gesetzt,
 * am Wochenende ein ganztaegiger Eintrag — dort gibt es keine
 * feste Zeit.
 */
function google_termin_url(array $a): string {
    $datum = (string)($a['datum'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum)) {
        return '';
    }
    $zone = new DateTimeZone('Europe/Berlin');
    $wt   = (int)date('w', strtotime($datum));
    $fest = OPEN_HOURS[$wt] ?? null;
    /* Am Wochenende steht die Zeit in der gewaehlten Session.
       block_zuordnen() liest sie auch aus aelteren Freitexten. */
    if ($fest === null && in_array($wt, REQUEST_DAYS, true)) {
        $fest = block_zuordnen((string)($a['wunschzeit'] ?? ''));
    }

    if ($fest !== null && preg_match('/(\d{2}:\d{2}).*?(\d{2}:\d{2})/', $fest, $m)) {
        $von = new DateTime($datum . ' ' . $m[1], $zone);
        $bis = new DateTime($datum . ' ' . $m[2], $zone);
        $von->setTimezone(new DateTimeZone('UTC'));
        $bis->setTimezone(new DateTimeZone('UTC'));
        $spanne = $von->format('Ymd\THis\Z') . '/' . $bis->format('Ymd\THis\Z');
    } else {
        // Ganztaegig: Google erwartet als Ende den Folgetag
        $spanne = date('Ymd', strtotime($datum)) . '/'
                . date('Ymd', strtotime($datum . ' +1 day'));
    }

    $personen = (int)($a['personen'] ?? 0);
    $titel = sprintf('%s – %d %s (%s)',
        (string)($a['angebot'] ?? 'Anfrage'), $personen,
        $personen === 1 ? 'Person' : 'Personen', (string)($a['name'] ?? ''));

    $zeilen = [
        'Angebot:   ' . (string)($a['angebot'] ?? '—'),
        'Personen:  ' . $personen,
        'Name:      ' . (string)($a['name'] ?? '—'),
        'E-Mail:    ' . (($a['email'] ?? '') !== '' ? $a['email'] : '—'),
        'Telefon:   ' . (($a['telefon'] ?? '') !== '' ? $a['telefon'] : '—'),
        'Zeit:      ' . (string)($a['zeit'] ?? '—'),
    ];
    if (($a['wunschzeit'] ?? '') !== '') {
        $zeilen[] = 'Zeitfenster: ' . $a['wunschzeit'];
    }
    if (($a['anlass'] ?? '') !== '') {
        $zeilen[] = 'Anlass:    ' . $a['anlass']
                  . (($a['anlass_text'] ?? '') !== '' ? ' — ' . $a['anlass_text'] : '');
    }
    if (($a['quelle'] ?? '') === 'hand') {
        $zeilen[] = 'Eingetragen von Hand (nicht über die Website)';
    }
    if (($a['nachricht'] ?? '') !== '') {
        $zeilen[] = '';
        $zeilen[] = 'Nachricht:';
        $zeilen[] = (string)$a['nachricht'];
    }

    return 'https://calendar.google.com/calendar/render?' . http_build_query([
        'action'   => 'TEMPLATE',
        'text'     => $titel,
        'dates'    => $spanne,
        'details'  => implode("\n", $zeilen),
        'location' => 'Tonflüstern, Hauptstraße 43, 64711 Erbach',
    ], '', '&', PHP_QUERY_RFC3986);
}

/**
 * Baut Betreff und Text für die Antwort an die Kundin oder den Kunden.
 * $art: 'bestaetigt' oder 'storniert'
 */
function vorlage(array $a, string $art): array {
    $wt_lang = ['Sonntag','Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag'];
    $ts    = strtotime((string)($a['datum'] ?? 'now'));
    $wt    = (int)date('w', $ts);
    $tag   = $wt_lang[$wt] . ', ' . date('d.m.Y', $ts);
    $kurz  = date('d.m.Y', $ts);
    $vname = trim(explode(' ', trim((string)($a['name'] ?? '')))[0]);
    $pers  = (int)($a['personen'] ?? 0);
    $ang   = (string)($a['angebot'] ?? 'Keramik bemalen');

    // Samstag und Sonntag laufen auf Anfrage — dort gibt es keine feste Zeit
    $wochenende = !isset(OPEN_HOURS[$wt]);

    /* Anrede: bei mehreren angemeldeten Personen das vertraute "ihr",
       bei einer einzelnen Person die foermliche Anrede "Sie". */
    $w = ($pers > 1)
        ? [
            'moechte'  => 'ihr zu Tonflüstern kommen möchtet',
            'dativ'    => 'euch',
            'akkusativ'=> 'euch',
            'kommt'    => 'kommt',
            'fragen'   => 'ihr Fragen habt, meldet euch',
            'possessiv'=> 'Eure',
            'deine'    => 'eure',
            'seid'     => 'seid ihr',
            'schreib'  => 'Schreibt',
            'frag'     => 'fragt',
          ]
        : [
            'moechte'  => 'Sie zu Tonflüstern kommen möchten',
            'dativ'    => 'Ihnen',
            'akkusativ'=> 'Sie',
            'kommt'    => 'kommen Sie',
            'fragen'   => 'Sie Fragen haben, melden Sie sich',
            'possessiv'=> 'Ihre',
            'deine'    => 'Ihre',
            'seid'     => 'sind Sie',
            'schreib'  => 'Schreiben Sie',
            'frag'     => 'fragen Sie',
          ];

    // Anfangszeit aus der Oeffnungszeit loesen: "15:00 – 18:00 Uhr" -> "15:00 Uhr"
    $beginn = '[Uhrzeit eintragen]';
    if (!$wochenende && preg_match('/(\d{1,2}:\d{2})/', OPEN_HOURS[$wt], $mm)) {
        $beginn = $mm[1] . ' Uhr';
    }

    // Oeffnungszeiten als Aufzaehlung, damit sie in den Absagen aktuell bleiben
    $zeilen = [];
    foreach (OPEN_HOURS as $t => $z) {
        $zeilen[] = '   ' . $wt_lang[$t] . ' von ' . $z;
    }
    $zeitenliste = implode("\n", $zeilen);

    /* ── Absage ── */
    if ($art === 'storniert') {

        if ($wochenende) {
            return [
                'betreff' => $w['possessiv'] . ' Anfrage für den ' . $kurz . ' – Tonflüstern',
                'text' =>
"Hallo $vname,

vielen Dank für {$w['deine']} Anfrage für den $tag!

Leider kann ich diesen Termin nicht einrichten. Samstage und Sonntage
kann ich nur anbieten, wenn es zeitlich passt — dieses Mal klappt es
leider nicht.

[Wenn du magst, hier kurz den Grund ergänzen.]

Unter der Woche {$w['seid']} jederzeit herzlich willkommen:

$zeitenliste

{$w['schreib']} mir einfach, welcher Tag {$w['dativ']} passt — oder {$w['frag']} gerne noch
einmal für ein anderes Wochenende an.

Es tut mir leid, dass es dieses Mal nicht klappt. Ich hoffe, wir sehen
uns bald!

" . GRUSS,
            ];
        }

        return [
            'betreff' => $w['possessiv'] . ' Anfrage für den ' . $kurz . ' – Tonflüstern',
            'text' =>
"Hallo $vname,

vielen Dank für {$w['deine']} Anfrage für den $tag!

Leider kann ich {$w['dativ']} diesen Termin nicht anbieten.

[Hier kurz den Grund ergänzen – zum Beispiel: der Tag ist inzwischen
ausgebucht.]

Sehr gerne finden wir einen anderen Termin:

$zeitenliste

{$w['schreib']} mir einfach, welcher Tag {$w['dativ']} passt.

Es tut mir leid, dass es dieses Mal nicht klappt. Ich hoffe, wir sehen
uns bald!

" . GRUSS,
        ];
    }

    /* ── Zusage ── */
    $hinweis = $wochenende
        ? "Da Samstage und Sonntage bei mir auf Anfrage laufen, trage ich\n{$w['dativ']} die oben genannte Uhrzeit ein."
        : "Bitte {$w['kommt']} zur angegebenen Anfangszeit, damit {$w['dativ']} genügend Zeit\nzum kreativen Gestalten bleibt.";

    return [
        'betreff' => $w['possessiv'] . ' Terminbestätigung – Tonflüstern',
        'text' =>
"Hallo $vname,

wie schön, dass {$w['moechte']}! Hiermit bestätige ich {$w['dativ']} gerne den folgenden Termin:

Angebot: $ang
Datum: $kurz
Beginn: $beginn
Personen: $pers

$hinweis

Die Bezahlung ist vor Ort bar oder mit Karte möglich. Falls sich noch etwas ändern sollte oder {$w['fragen']} gerne bei mir.

Ich freue mich auf eine schöne kreative Zeit mit {$w['dativ']}!

" . GRUSS,
    ];
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Anfragen – Tonflüstern</title>
<link rel="icon" href="favicon.ico" sizes="any">
<style>
  *{box-sizing:border-box}
  body{font-family:system-ui,-apple-system,sans-serif;background:#f4ece0;color:#291b0f;
       margin:0;padding:1.5rem;line-height:1.6}
  .wrap{max-width:1000px;margin:0 auto}
  header{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;
         gap:1rem;margin-bottom:2rem;padding-bottom:1rem;border-bottom:1px solid rgba(122,82,48,.2)}
  h1{font-size:1.4rem;margin:0;font-weight:500}
  a.logout{font-size:.75rem;color:#7a5230;text-decoration:none;border:1px solid rgba(122,82,48,.35);
           padding:.4rem 1rem}
  .hinweis{background:#e1d5c2;border-left:3px solid #7a5230;padding:.8rem 1.2rem;
           margin-bottom:1.5rem;font-size:.9rem;
           /* Bleibt oben stehen, auch wenn weiter unten in der Liste
              geklickt wurde — sonst steht die Antwort des Servers
              ausserhalb des Bildschirms und es sieht aus, als waere
              nichts passiert. */
           position:sticky;top:0;z-index:5;box-shadow:0 .4rem .6rem -.4rem rgba(41,27,15,.25)}
  .tag{background:#ebe2d2;margin-bottom:1.2rem;border-left:3px solid #7a5230}
  .tag.voll{border-left-color:#a84c2a}
  .tag-kopf{padding:.9rem 1.2rem;display:flex;justify-content:space-between;
            align-items:baseline;flex-wrap:wrap;gap:.5rem;background:rgba(122,82,48,.07)}
  .tag-kopf strong{font-size:1.05rem;font-weight:600}
  .zaehler{font-size:.85rem;font-weight:600;color:#7a5230}
  .wzeit.pruefen{color:#8a5a00;font-weight:600;}
  .rechenfehler{display:inline-block;margin-left:.5rem;font-size:.7rem;
    font-weight:700;color:#8a1c1c;background:#fde8e8;border-radius:4px;
    padding:.1rem .4rem;}
  .bf-klein.warn{color:#8a5a00;font-weight:600;}
  .ohne-fenster{display:inline-block;margin-left:.4rem;font-size:.68rem;
       font-weight:600;color:#a84c2a;border:1px solid rgba(168,76,42,.4);
       background:#f7e9e2;padding:.08rem .45rem;cursor:help}
  .tag-ausnahme{display:inline-block;margin-left:.5rem;font-size:.66rem;
       letter-spacing:.08em;text-transform:uppercase;font-weight:600;
       color:#a84c2a;border:1px solid rgba(168,76,42,.4);background:#f7e9e2;
       padding:.08rem .45rem;vertical-align:middle}
  .zaehler.voll{color:#a84c2a}
  /* Die Tabelle rollt in sich, nicht die ganze Seite. Sonst wanderten
     auf dem Handy die Knoepfe der letzten Spalte aus dem Bild heraus
     und liessen sich nicht mehr antippen. */
  .tabelle{overflow-x:auto;-webkit-overflow-scrolling:touch}
  table{width:100%;border-collapse:collapse;font-size:.87rem}
  th{text-align:left;font-weight:600;font-size:.7rem;letter-spacing:.1em;text-transform:uppercase;
     color:#7a5230;padding:.6rem 1.2rem;border-bottom:1px solid rgba(122,82,48,.15)}
  td{padding:.7rem 1.2rem;border-bottom:1px solid rgba(122,82,48,.09);vertical-align:top}
  /* ── Namenszeile ──
     In der Uebersicht steht nur der Name. Der ganze Streifen ist der
     Schalter, nicht nur das Wort — das trifft man auch auf dem Handy
     sicher. */
  .nz{padding:0}
  .namenknopf{display:flex;align-items:center;gap:.55rem;flex-wrap:wrap;
              width:100%;box-sizing:border-box;padding:.8rem 1.2rem;
              text-align:left;background:none;border:0;font:inherit;cursor:pointer}
  .namenknopf:hover{background:rgba(122,82,48,.07)}
  .namenknopf:focus-visible{outline:2px solid #7a5230;outline-offset:-2px}
  .nk-pfeil::before{content:'▸';color:#7a5230;font-size:.9rem}
  .namenknopf.offen .nk-pfeil::before{content:'▾'}
  .nk-name{font-size:1rem;font-weight:600;color:#291b0f}
  tr.arow.storniert .nk-name{text-decoration:line-through;opacity:.5}

  /* ── Aufgeklappte Angaben ── */
  .detailzeile td{background:rgba(122,82,48,.05);padding:.2rem 1.2rem 1.1rem}
  .dt{display:grid;gap:.85rem 1.6rem;
      grid-template-columns:repeat(auto-fit,minmax(190px,1fr))}
  .dz{font-size:.88rem;color:#291b0f;line-height:1.6}
  .dz.weit{grid-column:1/-1}
  .dl{display:block;font-size:.66rem;letter-spacing:.09em;text-transform:uppercase;
      color:#a8917a;margin-bottom:.15rem}
  .wzeit{display:inline-block;margin-top:.3rem;font-size:.76rem;color:#7a5230;
         background:#f0e7d8;padding:.15rem .45rem;white-space:nowrap}
  .danlass{display:inline-block;margin-top:.3rem;font-size:.78rem;color:#5e4535}
  .dt-aktionen{display:flex;gap:.5rem;flex-wrap:wrap;align-items:flex-start;
               margin-top:1.1rem;padding-top:.9rem;
               border-top:1px solid rgba(122,82,48,.15)}
  .dt-knoepfe{display:flex;gap:.3rem;flex-wrap:wrap}
  /* In der Knopfreihe sollen sie nebeneinander passen, nicht jeder
     ueber die ganze Breite wie frueher in der schmalen Spalte. */
  .dt-aktionen .mailknopf{width:auto;margin-top:0}
  .dt-aktionen .umbuchen{flex-basis:100%;margin-top:.2rem}

  tr.arow.storniert td{opacity:.6}
  .msg{color:#5e4535;font-size:.82rem;max-width:320px;white-space:pre-wrap;word-break:break-word}
  .ang{display:inline-block;font-size:.75rem;padding:.15rem .5rem;background:rgba(122,82,48,.1);
       border:1px solid rgba(122,82,48,.2);white-space:nowrap}
  .mailstatus{display:block;font-size:.7rem;margin-top:.25rem;line-height:1.4}
  .ms-ok  {color:#4a6b3a}
  .ms-fehl{color:#a84c2a;font-weight:600}
  .ms-aus {color:#a8917a}
  button{font-family:inherit;font-size:.72rem;padding:.3rem .7rem;border:1px solid rgba(122,82,48,.35);
         background:#f4ece0;color:#5e4535;cursor:pointer;white-space:nowrap}
  button:hover{background:#d4c5af}
  button.rot{border-color:rgba(168,76,42,.4);color:#a84c2a}
  button.gruen{background:#4a6b3a;border-color:#4a6b3a;color:#f4ece0}
  button.gruen:hover{background:#3d5930}
  .mailknopf{margin-top:.35rem;width:100%;background:#e1d5c2;border-color:rgba(122,82,48,.3)}
    .umbuchen { display: flex; gap: .3rem; align-items: center; flex-wrap: wrap;
                margin-top: .45rem; font-size: .75rem; }
    .umbuchen label { color: #a8917a; white-space: nowrap; }
    .umbuchen input[type=date] { font: inherit; padding: .2rem .35rem;
                border: 1px solid rgba(122,82,48,.3); background: #fff; color: #291b0f; }
    .umbuchen button { font-size: .75rem; padding: .25rem .6rem; }
    .umgebucht { display: inline-block; margin-top: .35rem; font-size: .72rem;
                 color: #7a5230; background: #f0e7d8; padding: .12rem .45rem; }
  .st{display:inline-block;font-size:.66rem;letter-spacing:.08em;text-transform:uppercase;
      padding:.08rem .45rem;border:1px solid;margin-right:.35rem}
  .st-offen{color:#7a5230;border-color:rgba(122,82,48,.35)}
  .st-best{color:#4a6b3a;border-color:rgba(74,107,58,.45);background:rgba(74,107,58,.09)}
  .st-stor{color:#a84c2a;border-color:rgba(168,76,42,.4)}
  .mailzeile td{background:rgba(122,82,48,.05);padding:0}
  .mailbox{padding:1.2rem}
  .mailbox label{display:block;font-size:.68rem;letter-spacing:.1em;text-transform:uppercase;
                 color:#7a5230;margin:.8rem 0 .25rem}
  .mailbox label:first-child{margin-top:0}
  .mailbox input,.mailbox textarea{width:100%;padding:.55rem .7rem;background:#fff;
       border:1px solid rgba(122,82,48,.25);font-family:inherit;font-size:.85rem;color:#291b0f}
  .mailbox textarea{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;line-height:1.55;resize:vertical}
  .mailaktionen{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.9rem}
  .mailaktionen button{padding:.5rem 1.1rem;font-size:.75rem}
  /* ── Anfrage bearbeiten ── */
  .bearbzeile td{background:rgba(122,82,48,.09);padding:0}
  .bearb{padding:1.2rem}
  .bearb-gitter{display:grid;gap:.9rem;
                grid-template-columns:repeat(auto-fit,minmax(180px,1fr))}
  .bf label{display:block;font-size:.68rem;letter-spacing:.1em;text-transform:uppercase;
            color:#7a5230;margin:0 0 .25rem}
  .bf input,.bf select,.bf textarea{width:100%;box-sizing:border-box;padding:.55rem .7rem;
       background:#fff;border:1px solid rgba(122,82,48,.25);
       font-family:inherit;font-size:.9rem;color:#291b0f}
  .bf textarea{line-height:1.5;resize:vertical}
  .bf-klein{display:block;margin-top:.25rem;font-size:.7rem;color:#a8917a}
  .bf.weit{grid-column:1/-1}
  .bearb-hinweis{font-size:.78rem;color:#5e4535;margin:1rem 0 0}
  .bearb-aktionen{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.9rem}
  .bearb-aktionen button{padding:.55rem 1.2rem;font-size:.78rem}
  /* ── Vergangene Anfragen ── */
  .archiv{background:#ebe2d2;margin-top:2.5rem;border-left:3px solid #7a5230}
  .archiv>summary{padding:1.2rem;font-size:1rem;font-weight:600;cursor:pointer;
                  list-style:none}
  .archiv>summary::-webkit-details-marker{display:none}
  .archiv>summary::before{content:'▸ ';color:#7a5230}
  .archiv[open]>summary::before{content:'▾ '}
  .archiv-suche{padding:0 1.2rem 1rem}
  .archiv-suche label{display:block;font-size:.68rem;letter-spacing:.1em;
                      text-transform:uppercase;color:#7a5230;margin-bottom:.25rem}
  .archiv-suche input{width:100%;max-width:26rem;box-sizing:border-box;padding:.6rem .7rem;
       background:#fff;border:1px solid rgba(122,82,48,.25);font-family:inherit;font-size:.95rem}
  #suche-zahl{display:inline-block;margin-top:.4rem;font-size:.75rem;color:#a8917a}
  #archivliste{max-height:32rem;overflow-y:auto;padding:0 1.2rem 1.2rem}
  .av{background:#fff;border-left:3px solid rgba(122,82,48,.3);
      padding:.7rem .9rem;margin-bottom:.5rem}
  .av-kopf{display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;font-size:.85rem}
  .av-wt{font-size:.75rem;color:#a8917a}
  .av-name{font-size:1rem;font-weight:600;margin:.2rem 0 .1rem}
  .av-zeile{font-size:.8rem;color:#5e4535}
  .av-kontakt{display:flex;gap:.9rem;flex-wrap:wrap;margin-top:.35rem;font-size:.88rem}
  .av-ohne{color:#a8917a;font-size:.8rem}
  .av-msg{margin-top:.4rem;font-size:.8rem;color:#5e4535;white-space:pre-wrap;
          word-break:break-word}
  .av-leer{padding:0 1.2rem 1.2rem;color:#a8917a;font-size:.9rem}
  /* ── Suchleiste ──
     Bleibt beim Scrollen oben stehen: Wer weit unten in der Liste
     ist, soll von dort aus suchen koennen, ohne erst hochzurollen. */
  .suchleiste{position:sticky;top:0;z-index:6;background:#f4ece0;
              padding:.9rem 0 1rem;margin-bottom:1.2rem;
              border-bottom:1px solid rgba(122,82,48,.15)}
  .suchleiste label{display:block;font-size:.68rem;letter-spacing:.1em;
                    text-transform:uppercase;color:#7a5230;margin-bottom:.3rem}
  .suchleiste input{width:100%;max-width:30rem;box-sizing:border-box;
       padding:.7rem .8rem;background:#fff;border:1px solid rgba(122,82,48,.3);
       font-family:inherit;font-size:1rem;color:#291b0f}
  .suchleiste button{margin-left:.5rem;padding:.5rem 1rem;font-size:.75rem}
  #top-zahl{display:block;margin-top:.4rem;font-size:.78rem;color:#7a5230}
  .keintreffer{color:#a8917a;font-size:.95rem;padding:2rem 0;text-align:center}

  /* ── Wochenend-Schalter ──
     Steht oben, damit der Zustand ins Auge faellt: Es ist leicht zu
     vergessen, dass die Website gerade keine Wochenendanfragen
     annimmt. */
  .woschalter{display:flex;gap:1rem;align-items:center;justify-content:space-between;
              flex-wrap:wrap;padding:.9rem 1.2rem;margin-bottom:1.2rem;
              border-left:3px solid #4a6b3a;background:#ebe2d2}
  .woschalter.aus{border-left-color:#a84c2a;background:#f0dfd6}
  .woschalter strong{display:block;font-size:.95rem}
  .woschalter span{font-size:.82rem;color:#5e4535}
  .woschalter{display:block}
  .wo-oben{display:flex;gap:1rem;align-items:center;justify-content:space-between;
           flex-wrap:wrap}
  .woschalter button{padding:.55rem 1.2rem;font-size:.78rem}
  .wo-tag{margin-top:.9rem;padding-top:.8rem;border-top:1px solid rgba(122,82,48,.2)}
  .wo-tag form{display:flex;gap:.5rem;align-items:center;flex-wrap:wrap}
  .wo-tag label{font-size:.8rem;color:#7a5230}
  .wo-tag input[type=date]{font:inherit;font-size:.85rem;padding:.35rem .45rem;
       border:1px solid rgba(122,82,48,.3);background:#fff;color:#291b0f}
  .wo-klein{display:block;margin-top:.4rem;font-size:.74rem;color:#a8917a}
  .wo-liste{margin-top:.9rem;padding-top:.8rem;border-top:1px solid rgba(122,82,48,.2)}
  .wo-liste-titel{display:block;font-size:.68rem;letter-spacing:.1em;
       text-transform:uppercase;color:#7a5230;margin-bottom:.4rem}
  .wo-eintrag{display:inline-flex;gap:.45rem;align-items:center;
       background:#fff;border:1px solid rgba(122,82,48,.25);
       padding:.25rem .3rem .25rem .6rem;margin:0 .4rem .4rem 0;font-size:.82rem}
  .wo-eintrag button{padding:.2rem .55rem;font-size:.72rem}

  /* ── Buchung von Hand ── */
  .handform{background:#ebe2d2;border-left:3px solid #7a5230;margin-bottom:1.8rem}
  .handform>summary{padding:.9rem 1.2rem;font-size:.95rem;font-weight:600;
                    cursor:pointer;list-style:none}
  .handform>summary::-webkit-details-marker{display:none}
  .handform>summary::before{content:'＋ ';color:#7a5230}
  .handform[open]>summary::before{content:'－ '}
  .hf-text{font-size:.83rem;color:#5e4535;margin:0 1.2rem .4rem;line-height:1.6}
  .bf-opt{text-transform:none;letter-spacing:0;color:#a8917a;font-size:.72rem}
  /* Das Kaestchen steht in einem .bf-Block, dessen Regel die
     Beschriftung gross schreibt. Hier gehoert Fliesstext hin. */
  .bf .hf-ausnahme{display:flex;gap:.6rem;align-items:flex-start;
       text-transform:none;letter-spacing:normal;color:#5e4535;
       font-size:.82rem;line-height:1.6;margin:0;cursor:pointer}
  .bf .hf-ausnahme input{margin-top:.2rem;width:1.05rem;height:1.05rem;flex:none;
       accent-color:#7a5230}
  .bf .hf-ausnahme strong{display:block;color:#291b0f;font-size:.86rem;
       text-transform:none;letter-spacing:normal}
  .st-hand{color:#7a5230;border-color:rgba(122,82,48,.35);background:#f0e7d8}
  .st-ausnahme{color:#a84c2a;border-color:rgba(168,76,42,.4);background:#f7e9e2}
  .archiv-text{padding:0 1.2rem 1rem;font-size:.8rem;color:#a8917a;margin:0}
  /* Die Liste der geblockten Tage hat feste Spalten, die sich nicht
     umbrechen lassen. Sie rollt deshalb in sich, statt die ganze
     Seite breiter zu machen. */
  .rolltabelle{overflow-x:auto;-webkit-overflow-scrolling:touch}
  /* Sieht aus wie die Knoepfe daneben, ist aber ein Verweis — die
     Regeln fuer button greifen bei einem a nicht, also hier noch
     einmal dieselbe Umrandung und Groesse. */
  a.gknopf{display:inline-block;box-sizing:border-box;text-align:center;
           text-decoration:none;font-size:.72rem;padding:.3rem .7rem;
           border:1px solid rgba(122,82,48,.35);background:#e1d5c2;color:#5e4535;
           white-space:nowrap;line-height:1.6}
  a.gknopf:hover{background:#d4c5af}
  .kal-schritte{margin:0 0 1rem;padding-left:1.2rem;font-size:.85rem;color:#5e4535;line-height:1.8}
  .kal-schritte li{margin-bottom:.2rem}
  .kal-url{background:#f4ece0;border:1px solid rgba(122,82,48,.25);padding:.7rem 1rem;
           font-family:ui-monospace,monospace;font-size:.78rem;word-break:break-all;margin:0}
  .kal-warn{font-size:.8rem;color:#a84c2a;margin:.9rem 0 0;line-height:1.6}

  .manuell{background:#ebe2d2;padding:1.2rem;margin-top:2.5rem;border-left:3px solid #7a5230}
  .manuell h2{font-size:1rem;margin:0 0 .5rem;font-weight:600}
  .manuell p{font-size:.83rem;color:#5e4535;margin:0 0 1rem}
  .manuell form{display:flex;gap:.6rem;flex-wrap:wrap;align-items:center}
  .manuell input{padding:.5rem;border:1px solid rgba(122,82,48,.3);background:#fff;font-family:inherit}
  .manuell button{padding:.55rem 1.2rem;background:#a84c2a;color:#f4ece0;border:none}
  .leer{color:#a8917a;font-size:.9rem;padding:2rem 0;text-align:center}
  .fuss{margin-top:2.5rem;font-size:.78rem;color:#a8917a}
  a{color:#7a5230}
  /* ── Handy ── */
  @media(max-width:640px){
    body{padding:1rem}
    .tabelle{overflow-x:visible}
    /* Angaben untereinander, Knoepfe ueber die ganze Breite —
       so bleibt alles mit dem Daumen erreichbar. */
    .dt{grid-template-columns:1fr}
    .detailzeile td{padding:.2rem 1rem 1rem}
    .namenknopf{padding:.85rem 1rem}
    .dt-knoepfe{width:100%}
    .dt-knoepfe button{flex:1 1 7rem}
    .dt-aktionen .mailknopf{width:100%}
    .mailbox,.bearb{padding:1.1rem}
    .bearb-aktionen button{width:100%}
    .msg{max-width:none}

    /* Datumsfeld und Knopf untereinander und auf ganzer Breite.
       Nebeneinander waren sie zusammen breiter als ein Handy. */
    .umbuchen{display:block}
    .umbuchen label{display:block;margin-bottom:.2rem}
    .umbuchen input[type=date]{width:100%;box-sizing:border-box;
                min-width:0;padding:.5rem .4rem}
    .umbuchen button{width:100%;margin-top:.4rem;padding:.55rem .6rem}
    button{min-height:2.4rem}
    .suchleiste{padding:.7rem 0 .8rem}
    .suchleiste button{margin:.4rem 0 0;width:100%}
    .wo-oben form,.wo-oben button{width:100%}
    .wo-tag input[type=date]{flex:1 1 9rem;min-width:0}
    .wo-tag button{width:100%}
    .hf-text{margin:0 1rem .4rem}
  }
</style>
</head>
<body>
<div class="wrap">

  <header>
    <h1>Anfragen — Tonflüstern</h1>
    <a class="logout" href="?logout=1">Abmelden</a>
  </header>

  <?php if ($hinweis !== ''): ?>
    <div class="hinweis"><?= $e($hinweis) ?></div>
  <?php endif; ?>

  <?php /* Einmalige Meldung nach der Bereinigung alter Freitexte */
  if ($bereinigt > 0): ?>
    <div class="hinweis">
      <?= $bereinigt ?> <?= $bereinigt === 1 ? 'ältere Anfrage wurde' : 'ältere Anfragen wurden' ?>
      einer der beiden Sessions zugeordnet — bei <?= $bereinigt === 1 ? 'ihr' : 'ihnen' ?>
      stand noch eine frei getippte Wunschzeit. Der ursprüngliche Text steht
      bei der Anfrage dabei: bitte einmal durchschauen und über
      „Bearbeiten“ speichern, dann verschwindet der Hinweis.
    </div>
  <?php endif; ?>

  <?php /* ── Suche ──
           Durchsucht beides auf einmal: die kommenden Tage oben und
           die vergangenen Anfragen unten. Es wird nichts nachgeladen,
           alles steht schon auf der Seite.                        */ ?>
  <div class="suchleiste">
    <label for="top-suche">Anfrage suchen</label>
    <input type="search" id="top-suche" autocomplete="off" spellcheck="false"
           placeholder="Name, E-Mail, Telefon, Datum &hellip;" oninput="allesFiltern()">
    <button type="button" id="such-weg" onclick="sucheLeeren()" hidden>Zurücksetzen</button>
    <span id="top-zahl"></span>
  </div>

  <?php /* ── Wochenende an oder aus ──
           Ein Knopf, kein Formular zum Ausfuellen: Der aktuelle
           Zustand steht daneben, und der Knopf sagt, was er tut. */
  $wo_zu = (bool)($d['wochenende_zu'] ?? false);
  /* Nur kommende Tage anzeigen — vergangene haetten keine Wirkung. */
  $wo_tage = array_values(array_filter(
      $d['wochenende_tage'] ?? [], fn($t) => $t >= $heute));
  sort($wo_tage); ?>
  <div class="woschalter <?= $wo_zu ? 'aus' : 'an' ?>">

    <div class="wo-oben">
      <div>
        <strong><?= $wo_zu ? 'Wochenende: Anfragen gestoppt' : 'Wochenende: Anfragen offen' ?></strong>
        <span><?= $wo_zu
          ? 'Samstag und Sonntag lassen sich auf der Website gerade nicht anfragen.'
          : 'Samstag und Sonntag können auf der Website angefragt werden.' ?></span>
      </div>
      <form method="post">
        <button type="submit" name="wochenende" value="<?= $wo_zu ? 'auf' : 'zu' ?>"
                class="<?= $wo_zu ? 'gruen' : '' ?>">
          <?= $wo_zu ? 'Alle wieder freigeben' : 'Alle Wochenenden stoppen' ?>
        </button>
      </form>
    </div>

    <?php /* Einzelner Tag — der haeufigere Fall: Ein Samstag ist
             voll, der naechste aber noch frei. */ ?>
    <div class="wo-tag">
      <form method="post">
        <label for="wo-tag">Nur einen einzelnen Tag stoppen</label>
        <?php /* Ohne required und ohne min: Passt der Wert nicht,
                 verweigert der Browser das Absenden wortlos. Die
                 Pruefung macht der Server, und der sagt auch, was
                 nicht stimmt. */ ?>
        <input type="date" id="wo-tag" name="wo_tag" autocomplete="off">
        <button type="submit" name="wo_tag_stopp" value="1">Diesen Tag stoppen</button>
      </form>
      <span class="wo-klein">nur Samstag und Sonntag — Mittwoch bis Freitag
        machst du mit „Plätze von Hand blocken“ weiter unten zu</span>
    </div>

    <?php if ($wo_tage): ?>
      <div class="wo-liste">
        <span class="wo-liste-titel">Gestoppte Tage</span>
        <?php foreach ($wo_tage as $t):
          $tts = strtotime($t); ?>
          <form method="post" class="wo-eintrag">
            <span><?= $e($wt_namen[(int)date('w', $tts)]) ?>, <?= date('d.m.Y', $tts) ?></span>
            <button type="submit" name="wo_tag_frei" value="<?= $e($t) ?>">freigeben</button>
          </form>
        <?php endforeach; ?>
        <?php if ($wo_zu): ?>
          <span class="wo-klein">Zurzeit sind ohnehin alle Wochenenden gestoppt.</span>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <?php /* ── Buchung von Hand ──
           Fuer alles, was am Telefon, per E-Mail oder im Laden
           vereinbart wurde. Zugeklappt, damit die Liste oben
           uebersichtlich bleibt.                                  */ ?>
  <details class="handform"<?= $hand_auf ? ' open' : '' ?>>
    <summary>Buchung von Hand eintragen</summary>
    <p class="hf-text">
      Für alles, was nicht über die Website kam — telefonisch, per E-Mail oder
      direkt im Laden. Der Eintrag erscheint danach ganz normal in der Liste oben
      und belegt dort auch Plätze. Eine E-Mail-Adresse ist nicht nötig.
    </p>
    <form method="post" class="bearb" novalidate>
      <div class="bearb-gitter">

        <div class="bf">
          <label for="h-datum">Datum</label>
          <input type="date" id="h-datum" name="h_datum" autocomplete="off"
                 value="<?= $e((string)$hw('datum', '')) ?>">
        </div>

        <div class="bf">
          <label for="h-pers">Personen</label>
          <input type="number" inputmode="numeric" id="h-pers" name="h_personen"
                 value="<?= $e((string)($hw('personen', '') === '' ? '' : (int)$hw('personen'))) ?>">
        </div>

        <div class="bf">
          <label for="h-ang">Angebot</label>
          <select id="h-ang" name="h_angebot">
            <?php foreach (ANGEBOTE as $opt): ?>
              <option value="<?= $e($opt) ?>"<?= $opt === (string)$hw('angebot', '') ? ' selected' : '' ?>><?= $e($opt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="bf">
          <label for="h-name">Name</label>
          <input type="text" id="h-name" name="h_name"
                 value="<?= $e((string)$hw('name', '')) ?>">
        </div>

        <div class="bf">
          <label for="h-mail">E-Mail <span class="bf-opt">(kann leer bleiben)</span></label>
          <input type="email" inputmode="email" autocapitalize="off" spellcheck="false"
                 id="h-mail" name="h_email" value="<?= $e((string)$hw('email', '')) ?>">
        </div>

        <div class="bf">
          <label for="h-tel">Telefon</label>
          <input type="tel" inputmode="tel" id="h-tel" name="h_telefon"
                 value="<?= $e((string)$hw('telefon', '')) ?>">
        </div>

        <div class="bf">
          <label for="h-anl">Anlass</label>
          <select id="h-anl" name="h_anlass">
            <option value=""<?= (string)$hw('anlass', '') === '' ? ' selected' : '' ?>>— keine Angabe —</option>
            <?php foreach (ANLAESSE as $opt): ?>
              <option value="<?= $e($opt) ?>"<?= $opt === (string)$hw('anlass', '') ? ' selected' : '' ?>><?= $e($opt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="bf">
          <label for="h-anlt">Ergänzung zum Anlass</label>
          <input type="text" id="h-anlt" name="h_anlass_text"
                 value="<?= $e((string)$hw('anlass_text', '')) ?>">
        </div>

        <div class="bf">
          <label for="h-zeit">Zeitfenster</label>
          <select id="h-zeit" name="h_wunschzeit">
            <option value=""<?= (string)$hw('wunschzeit', '') === '' ? ' selected' : '' ?>>— keines (nur Mi/Do/Fr) —</option>
            <?php foreach (WOCHENEND_BLOECKE as $i => $opt): ?>
              <option value="<?= $e($opt) ?>"<?= $opt === (string)$hw('wunschzeit', '') ? ' selected' : '' ?>><?= $i + 1 ?>. Session · <?= $e($opt) ?></option>
            <?php endforeach; ?>
          </select>
          <span class="bf-klein">Samstag und Sonntag laufen in zwei festen Sessions — eine davon muss es sein. An Mi/Do/Fr gelten die Öffnungszeiten.</span>
        </div>

        <div class="bf">
          <label for="h-status">Status</label>
          <select id="h-status" name="h_status">
            <option value="bestaetigt"<?= (string)$hw('status', 'bestaetigt') !== 'offen' ? ' selected' : '' ?>>bestätigt</option>
            <option value="offen"<?= (string)$hw('status', '') === 'offen' ? ' selected' : '' ?>>offen</option>
          </select>
          <span class="bf-klein">„bestätigt“ = fest vereinbart</span>
        </div>

        <div class="bf weit">
          <label for="h-msg">Notiz</label>
          <textarea id="h-msg" name="h_nachricht" rows="3"><?= $e((string)$hw('nachricht', '')) ?></textarea>
        </div>

        <div class="bf weit">
          <label class="hf-ausnahme">
            <input type="checkbox" name="h_ausnahme" value="1"<?= !empty($hw('ausnahme')) ? ' checked' : '' ?>>
            <span>
              <strong>Ausnahme an einem Ruhetag</strong>
              Montag und Dienstag ist sonst geschlossen. Mit diesem Haken trägst du
              trotzdem ein — etwa ein Event, eine Schulklasse oder Babyschalen.
              Über die Website bleibt der Tag weiterhin zu.
            </span>
          </label>
        </div>

      </div>
      <div class="bearb-aktionen">
        <button type="submit" class="gruen" name="hand_buchen" value="1">Buchung eintragen</button>
      </div>
    </form>
  </details>

  <?php if (!$tage): ?>
    <p class="leer">Noch keine Anfragen für kommende Tage.</p>
  <?php endif; ?>
  <p class="keintreffer" id="keintreffer" hidden>Zu dieser Suche gibt es keine Anfrage.</p>

  <?php foreach ($tage as $datum => $liste):
      $ts    = strtotime($datum);
      $wt    = (int)date('w', $ts);
      $bel   = belegt($d, $datum);
      $frei  = max(0, MAX_PER_DAY - $bel);
      $voll  = $frei === 0;
      $manu  = (int)($d['manuell'][$datum] ?? 0);
  ?>
    <div class="tag <?= $voll ? 'voll' : '' ?>" data-tag="<?= $e($datum) ?>">
      <div class="tag-kopf">
        <strong><?= $e($wt_namen[$wt]) ?>, <?= date('d.m.Y', $ts) ?>
          <?php /* An einem Ruhetag steht hier nur etwas, weil von Hand
                   eingetragen wurde — das gehoert benannt. */
          if (in_array($wt, CLOSED_DAYS, true)): ?>
            <span class="tag-ausnahme">Ruhetag — Ausnahme</span>
          <?php endif; ?>
        </strong>
        <?php /* Samstag und Sonntag laufen auf Anfrage — dort gibt es
                 keine feste Platzzahl, also auch keine Angabe wie
                 "noch 6 frei" oder "ausgebucht". Die Zahl der
                 angefragten Personen bleibt, die brauchst du zum
                 Planen. */
        $anfrage_tag = in_array($wt, REQUEST_DAYS, true);
        /* Am Wochenende haengen die Plaetze am Zeitfenster. Beide
           einzeln nennen — eine Summe waere irrefuehrend, weil sich
           eine Gruppe nicht auf zwei Fenster aufteilen laesst. */
        $bl_voll = $anfrage_tag;
        if ($anfrage_tag) {
            foreach (WOCHENEND_BLOECKE as $blk) {
                if (block_frei($d, $datum, $blk) > 0) { $bl_voll = false; break; }
            }
        } ?>
        <span class="zaehler <?= ($anfrage_tag ? $bl_voll : $voll) ? 'voll' : '' ?>">
          <?php if ($anfrage_tag): ?>
            <?php foreach (WOCHENEND_BLOECKE as $i => $blk):
              $b_bel = block_belegt($d, $datum, $blk); ?>
              <?= $i > 0 ? ' · ' : '' ?><?= $e($blk) ?>:
              <?= $b_bel ?> / <?= MAX_PER_DAY ?><?= $b_bel >= MAX_PER_DAY ? ' VOLL' : '' ?>
            <?php endforeach; ?>
            <?= $manu > 0 ? ' (' . $manu . ' von Hand für den ganzen Tag)' : '' ?>
            <?php /* Kontrollsumme: jede Person des Tages sitzt in
                     genau einem der beiden Fenster. Stimmen die
                     beiden Zahlen zusammen nicht mit den Personen
                     des Tages ueberein, waere das ein Rechenfehler –
                     dann steht es hier und faellt sofort auf. */
            $summe_f = 0;
            foreach (WOCHENEND_BLOECKE as $blk) { $summe_f += block_belegt($d, $datum, $blk); }
            $soll = belegt($d, $datum)
                  + (count(WOCHENEND_BLOECKE) - 1) * (int)($d['manuell'][$datum] ?? 0);
            foreach (WOCHENEND_BLOECKE as $blk) {
                $soll += (int)($d['manuell_block'][$datum][$blk] ?? 0);
            }
            if ($summe_f !== $soll): ?>
              <span class="rechenfehler" title="Bitte Tatjana Bescheid geben – die Zahlen gehen nicht auf.">
                ⚠ Zahlen prüfen
              </span>
            <?php endif; ?>
          <?php else: ?>
            <?= $bel ?> / <?= MAX_PER_DAY ?> belegt
            <?= $voll ? ' — AUSGEBUCHT' : ' — noch ' . $frei . ' frei' ?>
            <?= $manu > 0 ? ' (davon ' . $manu . ' von Hand)' : '' ?>
          <?php endif; ?>
        </span>
      </div>

      <?php if ($liste): ?>
      <div class="tabelle">
      <table>
        <?php /* Nur der Name steht offen da. Alles Weitere — Personen,
                 Angebot, Kontakt, Nachricht und die Knoepfe — steckt in
                 einer Zeile darunter, die erst auf Klick aufgeht. Bei
                 einem vollen Tag standen sonst zwanzig Spalten
                 nebeneinander, und man sah vor lauter Angaben die
                 Anfragen nicht mehr. Eine Kopfzeile braucht die
                 Tabelle dadurch nicht mehr.                        */ ?>
        <?php foreach ($liste as $a):
            $status = $a['status'] ?? 'offen';
            $stor   = $status === 'storniert';
            $best   = $status === 'bestaetigt';
            $vb     = vorlage($a, $stor ? 'storniert' : 'bestaetigt');
            $rid    = 'm' . preg_replace('/[^a-z0-9]/i', '', (string)($a['id'] ?? ''));

            /* Stand in dieser Anfrage gerade ein Tippfehler? Dann
               werden die zurueckgehaltenen Eingaben angezeigt statt
               der gespeicherten Werte, und das Formular steht offen —
               dann muss auch die Zeile darueber offen sein. */
            $b_auf = $bearb_id !== '' && $bearb_id === (string)($a['id'] ?? '');
            $bv    = function (string $k, $std = '') use ($a, $b_auf, $bearb_werte) {
                $quelle = $b_auf ? $bearb_werte : $a;
                return $quelle[$k] ?? $std;
            };
            /* Wie viele Plaetze waeren an diesem Tag frei, wenn diese
               Anfrage nicht mitgezaehlt wird? */
            $frei_ohne = $stor ? $frei : $frei + (int)($a['personen'] ?? 0);

            /* Alles, wonach gesucht werden kann, in einem Attribut —
               die Suche im Browser prueft dann nur eine Zeichenkette. */
            $such = mb_strtolower(implode(' ', [
                (string)($a['name'] ?? ''), (string)($a['email'] ?? ''),
                (string)($a['telefon'] ?? ''), (string)($a['nachricht'] ?? ''),
                (string)($a['angebot'] ?? ''), (string)($a['anlass'] ?? ''),
                (string)($a['anlass_text'] ?? ''), (string)($a['wunschzeit'] ?? ''),
                (string)($a['wunschzeit_alt'] ?? ''),
                date('d.m.Y', $ts), date('Y-m-d', $ts), $wt_namen[$wt],
                ($a['quelle'] ?? '') === 'hand' ? 'von hand' : '',
                $stor ? 'storniert' : ($best ? 'bestätigt' : 'offen'),
            ])); ?>

          <tr class="arow <?= $stor ? 'storniert' : '' ?>"
              data-such="<?= $e($such) ?>" data-rid="<?= $rid ?>">
            <td class="nz">
              <button type="button" class="namenknopf<?= $b_auf ? ' offen' : '' ?>"
                      id="<?= $rid ?>-k" onclick="zeileAuf('<?= $rid ?>')"
                      aria-expanded="<?= $b_auf ? 'true' : 'false' ?>"
                      aria-controls="<?= $rid ?>-d">
                <span class="nk-pfeil" aria-hidden="true"></span>
                <span class="nk-name"><?= $e($a['name'] ?? '') ?: '(ohne Namen)' ?></span>
                <span class="st <?= $stor ? 'st-stor' : ($best ? 'st-best' : 'st-offen') ?>">
                  <?= $stor ? 'storniert' : ($best ? 'bestätigt' : 'offen') ?>
                </span>
                <?php /* Woher die Buchung kam — von Hand eingetragene
                         haben keine Mails und keine IP. */
                if (($a['quelle'] ?? '') === 'hand'): ?>
                  <span class="st st-hand" title="nicht über die Website gebucht">von Hand</span>
                <?php endif; ?>
                <?php /* An einem Ruhetag eingetragen — faellt sonst nicht auf. */
                if (!empty($a['ausnahme'])): ?>
                  <span class="st st-ausnahme" title="an einem sonst geschlossenen Tag">Ausnahme</span>
                <?php endif; ?>
              </button>
            </td>
          </tr>

          <tr class="detailzeile" id="<?= $rid ?>-d"<?= $b_auf ? '' : ' hidden' ?>>
            <td>
              <div class="dt">

                <div class="dz">
                  <span class="dl">Personen</span>
                  <strong><?= (int)$a['personen'] ?></strong>
                </div>

                <div class="dz">
                  <span class="dl">Angebot</span>
                  <span class="ang"><?= $e($a['angebot'] ?? '—') ?></span>
                  <?php /* Am Wochenende laeuft alles in zwei festen
                           Sessions. Stand in der Anfrage urspruenglich
                           ein frei getippter Text, steht er daneben –
                           damit sich die Zuordnung pruefen laesst. */
                  if (($a['wunschzeit'] ?? '') !== ''):
                    $nr = array_search((string)$a['wunschzeit'], WOCHENEND_BLOECKE, true); ?>
                    <br><span class="wzeit"><?= $nr !== false ? ($nr + 1) . '. Session' : 'Zeitfenster' ?>: <strong><?= $e($a['wunschzeit']) ?></strong></span>
                    <?php if (($a['wunschzeit_alt'] ?? '') !== '' || array_key_exists('wunschzeit_alt', $a)): ?>
                      <br><span class="wzeit pruefen">ursprünglich getippt: „<?= $e(($a['wunschzeit_alt'] ?? '') !== '' ? $a['wunschzeit_alt'] : 'nichts') ?>“ — bitte einmal prüfen</span>
                    <?php endif; ?>
                  <?php endif; ?>
                  <?php /* Anlass — bei "Sonstiges" mit der kurzen Erklaerung */
                  if (($a['anlass'] ?? '') !== ''): ?>
                    <br><span class="danlass"><?= $e($a['anlass']) ?><?= ($a['anlass_text'] ?? '') !== ''
                        ? ' — ' . $e($a['anlass_text']) : '' ?></span>
                  <?php endif; ?>
                </div>

                <div class="dz">
                  <span class="dl">Kontakt</span>
                  <?php /* Von Hand eingetragene Buchungen haben nicht immer
                           eine Adresse — dann hier auch keinen leeren Link. */
                  if (($a['email'] ?? '') !== ''): ?>
                    <a href="mailto:<?= $e($a['email']) ?>"><?= $e($a['email']) ?></a>
                  <?php endif; ?>
                  <?php if (($a['telefon'] ?? '') !== ''): ?>
                    <?= ($a['email'] ?? '') !== '' ? '<br>' : '' ?><a href="tel:<?= $e($a['telefon']) ?>"><?= $e($a['telefon']) ?></a>
                  <?php endif; ?>
                  <?php if (($a['email'] ?? '') === '' && ($a['telefon'] ?? '') === ''): ?>
                    <span style="color:#a8917a">keine Kontaktangabe</span>
                  <?php endif; ?>
                </div>

                <div class="dz">
                  <span class="dl">Eingegangen</span>
                  <?= $e(date('d.m.Y, H:i', strtotime($a['erstellt'] ?? 'now'))) ?>
                  <?php
                    /* Wurde die automatische Antwort verschickt?
                       Fehlt der Eintrag ganz, stammt die Anfrage aus der Zeit
                       vor dieser Aufzeichnung — dann wird nichts angezeigt. */
                    if (array_key_exists('mail_kunde', $a)):
                        $mk = $a['mail_kunde'];
                        if ($mk === null): ?>
                          <span class="mailstatus ms-aus">automatische Antwort ist abgeschaltet</span>
                    <?php elseif ($mk): ?>
                          <span class="mailstatus ms-ok">✓ Bestätigung verschickt<?=
                            isset($a['mail_zeit']) ? ' · ' . $e(date('d.m. H:i', strtotime($a['mail_zeit']))) : '' ?></span>
                    <?php else: ?>
                          <span class="mailstatus ms-fehl">✕ Bestätigung konnte nicht verschickt werden</span>
                    <?php endif;
                    endif;
                    // Kam die Benachrichtigung an den Betrieb selbst durch?
                    if (array_key_exists('mail_betreiber', $a) && !$a['mail_betreiber']): ?>
                          <span class="mailstatus ms-fehl">✕ Benachrichtigung an dich fehlgeschlagen</span>
                    <?php endif; ?>
                </div>

                <div class="dz weit">
                  <span class="dl">Nachricht</span>
                  <span class="msg"><?= $e($a['nachricht'] ?? '') ?: '—' ?></span>
                </div>

                <?php
                /* Aeltere Eintraege haben noch das einzelne Feld — beide
                   Schreibweisen anzeigen, damit nichts verloren geht. */
                $weg = $a['verschoben'] ?? (($a['verschoben_von'] ?? '') !== '' ? [$a['verschoben_von']] : []);
                $bhist = $a['bearbeitet'] ?? [];
                if ((is_array($weg) && $weg) || (is_array($bhist) && $bhist)): ?>
                  <div class="dz weit">
                    <span class="dl">Verlauf</span>
                    <?php if (is_array($weg) && $weg):
                      /* Bei vielen Verschiebungen wuerde die Kette sonst ueber
                         mehrere Zeilen laufen. Interessant sind die letzten
                         Stationen — die vollstaendige Kette steht im Tooltip. */
                      $alle = array_map(fn($t) => date('d.m.', strtotime($t)), $weg);
                      $alle[] = date('d.m.Y', strtotime($a['datum'] ?? 'now'));
                      $kurz  = count($alle) > 4 ? array_slice($alle, -4) : $alle;
                      $text  = (count($alle) > 4 ? '… → ' : '') . implode(' → ', $kurz); ?>
                      <span class="umgebucht" title="<?= count($weg) ?>× verschoben: <?= $e(implode(' → ', $alle)) ?>">
                        verschoben: <?= $e($text) ?></span>
                    <?php endif; ?>
                    <?php if (is_array($bhist) && $bhist):
                      $letzte = end($bhist);
                      $felder = is_array($letzte['felder'] ?? null) ? $letzte['felder'] : []; ?>
                      <span class="umgebucht" title="<?= count($bhist) ?>× bearbeitet, zuletzt: <?= $e(implode(', ', $felder)) ?>">
                        bearbeitet: <?= $e(date('d.m. H:i', strtotime((string)($letzte['zeit'] ?? 'now')))) ?></span>
                    <?php endif; ?>
                  </div>
                <?php endif; ?>

              </div>

              <div class="dt-aktionen">
                <form method="post" class="dt-knoepfe">
                  <?php if ($stor): ?>
                    <button name="aktivieren" value="<?= $e($a['id'] ?? '') ?>">Aktivieren</button>
                  <?php else: ?>
                    <?php if (!$best): ?>
                      <button class="gruen" name="bestaetigen" value="<?= $e($a['id'] ?? '') ?>">Bestätigen</button>
                    <?php endif; ?>
                    <button name="stornieren" value="<?= $e($a['id'] ?? '') ?>">Stornieren</button>
                  <?php endif; ?>
                  <button class="rot" name="loeschen" value="<?= $e($a['id'] ?? '') ?>"
                          onclick="return confirm('Diese Anfrage endgültig löschen?')">Löschen</button>
                </form>

                <button type="button" class="mailknopf" onclick="mailAuf('<?= $rid ?>')">
                  <?= $stor ? 'Absage schreiben' : 'Bestätigung schreiben' ?>
                </button>
                <button type="button" class="mailknopf" onclick="bearbAuf('<?= $rid ?>')">Bearbeiten</button>
                <?php /* Sofort in den Google Kalender — das Abo holt Google
                         nur alle paar Stunden ab. */
                $gurl = google_termin_url($a);
                if ($gurl !== '' && !$stor): ?>
                  <a class="mailknopf gknopf" href="<?= $e($gurl) ?>"
                     target="_blank" rel="noopener noreferrer">In Google Kalender</a>
                <?php endif; ?>

                <?php /* Umbuchen: Der Server prueft, ob der Zieltag buchbar
                         ist und genug Platz hat. */ ?>
                <form method="post" class="umbuchen">
                  <label for="<?= $rid ?>-neu">Verschieben auf</label>
                  <?php /* Bewusst ohne required, min und max: Passt der Wert
                           nicht dazu, verweigert der Browser das Absenden
                           wortlos — der Knopf tut dann scheinbar nichts.
                           Die Pruefung macht ohnehin der Server, und der
                           sagt auch, was nicht stimmt. */ ?>
                  <input type="date" id="<?= $rid ?>-neu" name="neues_datum"
                         autocomplete="off"
                         value="<?= $e($a['datum'] ?? '') ?>">
                  <button type="submit" name="verschieben" value="<?= $e($a['id'] ?? '') ?>">Verschieben</button>
                </form>
              </div>
            </td>
          </tr>

          <tr class="mailzeile" id="<?= $rid ?>" hidden>
            <td>
              <div class="mailbox">
                <label>Empfänger</label>
                <input type="text" id="<?= $rid ?>-to" value="<?= $e($a['email'] ?? '') ?>">

                <label>Betreff</label>
                <input type="text" id="<?= $rid ?>-sub" value="<?= $e($vb['betreff']) ?>">

                <label>Nachricht — du kannst den Text vor dem Senden anpassen</label>
                <textarea id="<?= $rid ?>-body" rows="16"><?= $e($vb['text']) ?></textarea>

                <div class="mailaktionen">
                  <button type="button" class="gruen" onclick="mailOeffnen('<?= $rid ?>')"><?= WEBMAIL_COMPOSE !== '' ? 'Im Webmail öffnen' : 'In E-Mail-Programm öffnen' ?></button>
                  <button type="button" onclick="mailKopieren('<?= $rid ?>', this)">Text kopieren</button>
                  <button type="button" onclick="mailZu('<?= $rid ?>')">Schließen</button>
                </div>
              </div>
            </td>
          </tr>

          <?php /* ── Anfrage bearbeiten ──
                   Ein eigenes Formular, absichtlich getrennt von den
                   Knoepfen oben: Liegt alles in einem Formular,
                   bestaetigt die Eingabetaste in einem Textfeld die
                   Anfrage, statt die Aenderung zu speichern.

                   novalidate: Die Pruefung macht der Server. Der
                   Browser wuerde sonst bei einer Kleinigkeit wortlos
                   blockieren, und der Knopf saehe aus, als taete er
                   nichts.                                          */ ?>
          <tr class="bearbzeile" id="<?= $rid ?>-b"<?= $b_auf ? '' : ' hidden' ?>>
            <td>
              <form method="post" class="bearb" novalidate>
                <div class="bearb-gitter">

                  <div class="bf">
                    <label for="<?= $rid ?>-b-pers">Personen</label>
                    <input type="number" inputmode="numeric" id="<?= $rid ?>-b-pers"
                           name="b_personen" value="<?= $e((string)(int)$bv('personen', 0)) ?>">
                    <?php
                    /* Am Wochenende zaehlt das Zeitfenster dieser Anfrage,
                       sonst der ganze Tag. */
                    if (in_array($wt, REQUEST_DAYS, true)) {
                        $blk = (string)($a['wunschzeit'] ?? '');
                        if (in_array($blk, WOCHENEND_BLOECKE, true)) {
                            $moeglich = block_frei($d, $datum, $blk)
                                      + ($stor ? 0 : (int)($a['personen'] ?? 0));
                            $wo = 'in diesem Zeitfenster';
                        } else {
                            $moeglich = null;
                        }
                    } else {
                        $moeglich = (int)$frei_ohne;
                        $wo = 'an diesem Tag';
                    }
                    if ($moeglich !== null): ?>
                      <span class="bf-klein"><?= $e($wo) ?> wären <?= (int)$moeglich ?> möglich</span>
                    <?php endif; ?>
                  </div>

                  <div class="bf">
                    <label for="<?= $rid ?>-b-ang">Angebot</label>
                    <select id="<?= $rid ?>-b-ang" name="b_angebot">
                      <?php
                      $ang_jetzt = (string)$bv('angebot', '');
                      $ang_liste = ANGEBOTE;
                      // Steht dort etwas Unbekanntes, geht es nicht verloren
                      if ($ang_jetzt !== '' && !in_array($ang_jetzt, $ang_liste, true)) {
                          $ang_liste[] = $ang_jetzt;
                      }
                      foreach ($ang_liste as $opt): ?>
                        <option value="<?= $e($opt) ?>"<?= $opt === $ang_jetzt ? ' selected' : '' ?>><?= $e($opt) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>

                  <div class="bf">
                    <label for="<?= $rid ?>-b-name">Name</label>
                    <input type="text" id="<?= $rid ?>-b-name" name="b_name"
                           value="<?= $e((string)$bv('name', '')) ?>">
                  </div>

                  <div class="bf">
                    <label for="<?= $rid ?>-b-mail">E-Mail</label>
                    <input type="email" inputmode="email" autocapitalize="off" spellcheck="false"
                           id="<?= $rid ?>-b-mail" name="b_email"
                           value="<?= $e((string)$bv('email', '')) ?>">
                  </div>

                  <div class="bf">
                    <label for="<?= $rid ?>-b-tel">Telefon</label>
                    <input type="tel" inputmode="tel" id="<?= $rid ?>-b-tel" name="b_telefon"
                           value="<?= $e((string)$bv('telefon', '')) ?>">
                  </div>

                  <div class="bf">
                    <label for="<?= $rid ?>-b-anl">Anlass</label>
                    <select id="<?= $rid ?>-b-anl" name="b_anlass">
                      <?php
                      $anl_jetzt = (string)$bv('anlass', '');
                      $anl_liste = ANLAESSE;
                      if ($anl_jetzt !== '' && !in_array($anl_jetzt, $anl_liste, true)) {
                          $anl_liste[] = $anl_jetzt;
                      } ?>
                      <option value=""<?= $anl_jetzt === '' ? ' selected' : '' ?>>— keine Angabe —</option>
                      <?php foreach ($anl_liste as $opt): ?>
                        <option value="<?= $e($opt) ?>"<?= $opt === $anl_jetzt ? ' selected' : '' ?>><?= $e($opt) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>

                  <div class="bf">
                    <label for="<?= $rid ?>-b-anlt">Ergänzung zum Anlass</label>
                    <input type="text" id="<?= $rid ?>-b-anlt" name="b_anlass_text"
                           value="<?= $e((string)$bv('anlass_text', '')) ?>">
                  </div>

                  <div class="bf">
                    <label for="<?= $rid ?>-b-zeit">Zeitfenster</label>
                    <?php
                    /* Am Wochenende gibt es nur die zwei Sessions.
                       Steht in der Anfrage noch ein frei getippter
                       Text, ist die daraus gelesene Session
                       vorausgewaehlt und der Originaltext steht
                       darunter – zum Pruefen und Richtigstellen. */
                    $wz_jetzt = (string)$bv('wunschzeit', '');
                    $wz_we    = in_array((int)date('w', strtotime((string)($a['datum'] ?? 'now'))),
                                         REQUEST_DAYS, true);
                    $wz_wahl  = $wz_we ? block_zuordnen($wz_jetzt) : $wz_jetzt; ?>
                    <select id="<?= $rid ?>-b-zeit" name="b_wunschzeit">
                      <?php if (!$wz_we): ?>
                        <option value=""<?= $wz_wahl === '' ? ' selected' : '' ?>>— keines (Mi/Do/Fr) —</option>
                      <?php endif; ?>
                      <?php foreach (WOCHENEND_BLOECKE as $i => $opt): ?>
                        <option value="<?= $e($opt) ?>"<?= $opt === $wz_wahl ? ' selected' : '' ?>><?= $i + 1 ?>. Session · <?= $e($opt) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <?php if ($wz_we && array_key_exists('wunschzeit_alt', $a)): ?>
                      <span class="bf-klein warn">Ursprünglich getippt: <strong><?= $e(((string)($a['wunschzeit_alt'] ?? '')) !== '' ? (string)$a['wunschzeit_alt'] : 'nichts') ?></strong> — stimmt die Session? Speichern bestätigt sie.</span>
                    <?php else: ?>
                      <span class="bf-klein">nur am Wochenende — sonst gelten die Öffnungszeiten</span>
                    <?php endif; ?>
                  </div>

                  <div class="bf weit">
                    <label for="<?= $rid ?>-b-msg">Nachricht</label>
                    <textarea id="<?= $rid ?>-b-msg" name="b_nachricht" rows="4"><?= $e((string)$bv('nachricht', '')) ?></textarea>
                  </div>

                </div>

                <p class="bearb-hinweis">
                  Termin steht auf <strong><?= $e(date('d.m.Y', strtotime((string)($a['datum'] ?? 'now')))) ?></strong>.
                  Das Datum änderst du mit <em>Verschieben</em>, den Status mit den Knöpfen darüber.
                </p>

                <div class="bearb-aktionen">
                  <button type="submit" class="gruen" name="bearbeiten"
                          value="<?= $e((string)($a['id'] ?? '')) ?>">Änderungen speichern</button>
                  <button type="button" onclick="bearbZu('<?= $rid ?>')">Abbrechen</button>
                </div>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
      </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>

  <?php /* ── VERGANGENE ANFRAGEN ────────────────────────────────
           Sie blockieren keine Plaetze mehr und stehen deshalb nicht
           in der Liste oben. Gespeichert sind sie aber weiter — und
           genau dann wird die Adresse gebraucht, wenn jemand nach
           dem Termin noch etwas fragt oder ein Stueck abholt.
           Deshalb hier zum Nachschlagen, mit einem Suchfeld ueber
           Name, E-Mail, Telefon, Nachricht und Datum.            */ ?>
  <?php if ($vergangen): ?>
  <details class="archiv">
    <summary>Vergangene Anfragen (<?= count($vergangen) ?>) — zum Nachschlagen</summary>

    <p class="archiv-text">Die Suche oben auf der Seite findet diese Anfragen mit.</p>

    <div id="archivliste">
      <?php foreach ($vergangen as $a):
        $ts   = strtotime((string)($a['datum'] ?? 'now'));
        $st   = $a['status'] ?? 'offen';
        /* Alles, wonach gesucht werden kann, in einem Attribut —
           damit die Suche im Browser nur eine Zeichenkette prueft. */
        $such = mb_strtolower(implode(' ', [
            (string)($a['name'] ?? ''), (string)($a['email'] ?? ''),
            (string)($a['telefon'] ?? ''), (string)($a['nachricht'] ?? ''),
            (string)($a['angebot'] ?? ''), (string)($a['anlass'] ?? ''),
            (string)($a['anlass_text'] ?? ''),
            date('d.m.Y', $ts), date('Y-m-d', $ts), $wt_namen[(int)date('w', $ts)],
        ])); ?>
        <div class="av" data-such="<?= $e($such) ?>">
          <div class="av-kopf">
            <strong><?= $e(date('d.m.Y', $ts)) ?></strong>
            <span class="av-wt"><?= $e($wt_namen[(int)date('w', $ts)]) ?></span>
            <span class="st <?= $st === 'storniert' ? 'st-stor' : ($st === 'bestaetigt' ? 'st-best' : 'st-offen') ?>">
              <?= $st === 'storniert' ? 'storniert' : ($st === 'bestaetigt' ? 'bestätigt' : 'offen') ?>
            </span>
          </div>
          <div class="av-name"><?= $e($a['name'] ?? '') ?></div>
          <div class="av-zeile">
            <?= (int)($a['personen'] ?? 0) ?> <?= (int)($a['personen'] ?? 0) === 1 ? 'Person' : 'Personen' ?>
            · <?= $e($a['angebot'] ?? '—') ?>
            <?php if (($a['anlass'] ?? '') !== ''): ?> · <?= $e($a['anlass']) ?><?php endif; ?>
          </div>
          <div class="av-kontakt">
            <?php if (($a['email'] ?? '') !== ''): ?>
              <a href="mailto:<?= $e($a['email']) ?>"><?= $e($a['email']) ?></a>
            <?php endif; ?>
            <?php if (($a['telefon'] ?? '') !== ''): ?>
              <a href="tel:<?= $e($a['telefon']) ?>"><?= $e($a['telefon']) ?></a>
            <?php else: ?>
              <span class="av-ohne">keine Telefonnummer angegeben</span>
            <?php endif; ?>
          </div>
          <?php if (($a['nachricht'] ?? '') !== ''): ?>
            <div class="av-msg"><?= $e($a['nachricht']) ?></div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <p class="av-leer" id="archiv-leer" hidden>Dazu ist nichts gespeichert.</p>
  </details>
  <?php endif; ?>

  <?php
  /* ── BEWERTUNGEN ──────────────────────────────────────────
     Neue zuerst: das sind die, die auf eine Entscheidung warten.
     Nichts davon steht auf der Website, solange es nicht
     freigegeben wurde.                                       */
  $bw_neu  = [];
  $bw_frei = [];
  foreach (array_reverse($d['bewertungen']) as $b) {
      if (($b['status'] ?? 'neu') === 'frei') { $bw_frei[] = $b; } else { $bw_neu[] = $b; }
  }
  $sterne = fn(int $n) => str_repeat('★', max(0, min(5, $n))) . str_repeat('☆', 5 - max(0, min(5, $n)));
  ?>
  <div class="manuell">
    <h2>Bewertungen<?= $bw_neu ? ' — ' . count($bw_neu) . ' wartet' . (count($bw_neu) === 1 ? '' : 'en') . ' auf dich' : '' ?></h2>
    <p>
      Neue Bewertungen stehen <strong>nicht</strong> auf der Website. Sie erscheinen
      dort erst, wenn du sie hier freigibst.
    </p>

    <?php if (!$bw_neu && !$bw_frei): ?>
      <p style="color:#a8917a">Noch keine Bewertungen eingegangen.</p>
    <?php endif; ?>

    <?php foreach ([['Wartet auf Freigabe', $bw_neu, false], ['Steht auf der Website', $bw_frei, true]] as [$titel, $gruppe, $ist_frei]):
      if (!$gruppe) continue; ?>
      <h3 style="font-size:.8rem;letter-spacing:.14em;text-transform:uppercase;color:#7a5230;margin:1.4rem 0 .6rem;">
        <?= $e($titel) ?> (<?= count($gruppe) ?>)
      </h3>
      <?php foreach ($gruppe as $b): ?>
        <div style="background:#fff;border-left:3px solid <?= $ist_frei ? '#4a7a3a' : '#a84c2a' ?>;padding:.8rem 1rem;margin-bottom:.6rem;">
          <div style="font-size:.85rem;">
            <strong><?= $e($b['name'] ?? '') ?></strong>
            <span style="color:#c8a24a;letter-spacing:.1em;"><?= $sterne((int)($b['sterne'] ?? 0)) ?></span>
            <span style="color:#a8917a;font-size:.75rem;">
              <?= $e(date('d.m.Y H:i', strtotime($b['erstellt'] ?? 'now'))) ?>
            </span>
          </div>
          <p style="font-size:.85rem;color:#5e4535;margin:.4rem 0 .6rem;white-space:pre-wrap;"><?= $e($b['text'] ?? '') ?></p>
          <form method="post" style="display:inline">
            <?php if ($ist_frei): ?>
              <button type="submit" name="bw_zurueck" value="<?= $e($b['id'] ?? '') ?>">Von der Website nehmen</button>
            <?php else: ?>
              <button type="submit" name="bw_frei" value="<?= $e($b['id'] ?? '') ?>" class="gruen">Freigeben</button>
            <?php endif; ?>
          </form>
          <form method="post" style="display:inline"
                onsubmit="return confirm('Diese Bewertung endgültig löschen?')">
            <button type="submit" name="bw_loeschen" value="<?= $e($b['id'] ?? '') ?>">Löschen</button>
          </form>
        </div>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </div>

  <div class="manuell">
    <h2>Plätze von Hand blocken</h2>
    <p>
      Für Buchungen die nicht über die Website kamen — telefonisch, per E-Mail oder direkt im Laden.
      Diese Plätze zählen zusätzlich zu den Anfragen oben. Trage <strong>0</strong> ein, um einen Handeintrag zu entfernen.
    </p>
    <form method="post">
      <label style="display:block;margin-bottom:.3rem;font-size:.8rem;color:#7a5230;">Datum und Anzahl der Plätze</label>
      <input type="date" name="manuell_datum" required>
      <input type="number" name="manuell_anzahl" min="0" max="<?= MAX_PER_DAY ?>"
             value="<?= MAX_PER_DAY ?>" required style="width:90px">

      <?php /* Am Wochenende laesst sich ein einzelnes Zeitfenster
               blocken, statt gleich den ganzen Tag. An festen Tagen
               gibt es keine Zeitfenster — dann bleibt es beim Tag. */ ?>
      <div style="margin:.9rem 0 .2rem;">
        <label for="m-block" style="display:block;margin-bottom:.4rem;font-size:.8rem;color:#7a5230;">
          Ganzer Tag oder nur ein Zeitfenster?
        </label>
        <select name="manuell_block" id="m-block"
                style="font:inherit;font-size:.85rem;padding:.4rem .5rem;
                       border:1px solid rgba(122,82,48,.3);background:#fff;color:#291b0f">
          <option value="">ganzer Tag</option>
          <?php foreach (WOCHENEND_BLOECKE as $blk): ?>
            <option value="<?= $e($blk) ?>">nur <?= $e($blk) ?></option>
          <?php endforeach; ?>
        </select>
        <span style="display:block;margin-top:.35rem;font-size:.76rem;color:#a8917a;line-height:1.6;">
          Ein Zeitfenster geht nur am Samstag und Sonntag. „Ganzer Tag“ blockt wie bisher
          beide Zeitfenster zugleich.
        </span>
      </div>

      <div style="margin:.9rem 0 .2rem;">
        <label style="display:block;margin-bottom:.4rem;font-size:.8rem;color:#7a5230;">
          Wie soll der Tag auf der Website heißen, wenn kein Platz mehr frei ist?
        </label>
        <label style="display:inline-block;margin-right:1.2rem;font-size:.85rem;">
          <input type="radio" name="manuell_art" value="zu" checked> geschlossen
        </label>
        <label style="display:inline-block;margin-right:1.2rem;font-size:.85rem;">
          <input type="radio" name="manuell_art" value="voll"> ausgebucht
        </label>
      </div>
      <p style="font-size:.78rem;color:#a8917a;margin:.2rem 0 .9rem;line-height:1.6;">
        Das wirkt sich erst aus, wenn der Tag voll ist. Blockst du nur
        einzelne Plätze, bleibt der Tag normal buchbar.
      </p>

      <button type="submit">Speichern</button>
    </form>

    <?php
    /* Was gerade geblockt ist — sonst muss man raten, ob ein
       Eintrag noch steht und wie er nach aussen heisst. */
    $heute_str = date('Y-m-d');
    $offen = [];
    foreach ($d['manuell'] as $datum => $anzahl) {
        if ($datum >= $heute_str && (int)$anzahl > 0) { $offen[$datum] = (int)$anzahl; }
    }
    ksort($offen);

    /* Dasselbe fuer einzeln geblockte Zeitfenster. Sie stehen in
       einer eigenen Liste, weil sie nur einen Teil des Tages
       betreffen und getrennt freigegeben werden. */
    $offen_bl = [];
    foreach (($d['manuell_block'] ?? []) as $datum => $bloecke) {
        if ($datum < $heute_str || !is_array($bloecke)) { continue; }
        foreach ($bloecke as $blk => $anzahl) {
            if ((int)$anzahl > 0) { $offen_bl[] = [$datum, (string)$blk, (int)$anzahl]; }
        }
    }
    usort($offen_bl, fn($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]);

    if ($offen_bl): ?>
      <h3 style="font-size:.8rem;letter-spacing:.14em;text-transform:uppercase;color:#7a5230;margin:1.6rem 0 .6rem;">
        Einzelne Zeitfenster geblockt (<?= count($offen_bl) ?>)
      </h3>
      <div class="rolltabelle">
      <table style="width:100%;border-collapse:collapse;font-size:.85rem;">
        <?php
        $kurz_b = ['So','Mo','Di','Mi','Do','Fr','Sa'];
        foreach ($offen_bl as [$datum, $blk, $anzahl]):
          $bel  = block_belegt($d, $datum, $blk);
          $rest = max(0, MAX_PER_DAY - $bel); ?>
          <tr style="border-bottom:1px solid rgba(122,82,48,.12);">
            <td style="padding:.45rem .6rem .45rem 0;white-space:nowrap;">
              <strong><?= $e(date('d.m.Y', strtotime($datum))) ?></strong>
              <span style="color:#a8917a"><?= $kurz_b[(int)date('w', strtotime($datum))] ?></span>
            </td>
            <td style="padding:.45rem .6rem;white-space:nowrap;"><?= $e($blk) ?></td>
            <td style="padding:.45rem .6rem;white-space:nowrap;">
              <?= (int)$anzahl ?> von Hand
            </td>
            <td style="padding:.45rem .6rem;color:#5e4535;">
              <?php if ($rest <= 0): ?>
                zeigt: <strong>belegt</strong>
              <?php else: ?>
                <span style="color:#a8917a">noch <?= $rest ?> frei</span>
              <?php endif; ?>
            </td>
            <td style="padding:.45rem 0;text-align:right;">
              <form method="post" style="display:inline">
                <input type="hidden" name="manuell_datum" value="<?= $e($datum) ?>">
                <input type="hidden" name="manuell_block" value="<?= $e($blk) ?>">
                <input type="hidden" name="manuell_anzahl" value="0">
                <button type="submit">Freigeben</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
      </div>
    <?php endif; ?>

    <?php if ($offen): ?>
      <h3 style="font-size:.8rem;letter-spacing:.14em;text-transform:uppercase;color:#7a5230;margin:1.6rem 0 .6rem;">
        Ganze Tage geblockt (<?= count($offen) ?>)
      </h3>
      <div class="rolltabelle">
      <table style="width:100%;border-collapse:collapse;font-size:.85rem;">
        <?php foreach ($offen as $datum => $anzahl):
          $art = $d['manuell_art'][$datum] ?? '';
          /* Ob der Tag zu ist, entscheidet die GESAMTE Belegung —
             Handeintrag plus Anfragen. Ein Tag mit fuenf geblockten
             Plaetzen ist nicht zu, auch wenn beim Blocken
             "geschlossen" gewaehlt wurde. Das Wort greift erst,
             wenn kein Platz mehr frei ist.                        */
          $gesamt = belegt($d, $datum);
          $rest   = max(0, MAX_PER_DAY - $gesamt);
          $voll   = $rest <= 0;
          // Ohne Festlegung gilt die alte Regel: ganz geblockt = geschlossen
          $zeigt  = $art === 'voll' ? 'ausgebucht' : 'geschlossen';
          ?>
          <tr style="border-bottom:1px solid rgba(122,82,48,.12);">
            <td style="padding:.45rem .6rem .45rem 0;white-space:nowrap;">
              <strong><?= $e(date('d.m.Y', strtotime($datum))) ?></strong>
              <?php /* date('D') liefert Englisch — die Kuerzel stehen darum hier. */
              $kurz = ['So','Mo','Di','Mi','Do','Fr','Sa']; ?>
              <span style="color:#a8917a"><?= $kurz[(int)date('w', strtotime($datum))] ?></span>
            </td>
            <td style="padding:.45rem .6rem;white-space:nowrap;">
              <?= (int)$anzahl ?> von Hand<?= $gesamt > $anzahl ? ' · ' . ($gesamt - (int)$anzahl) . ' gebucht' : '' ?>
            </td>
            <td style="padding:.45rem .6rem;color:#5e4535;">
              <?php if ($voll): ?>
                zeigt: <strong><?= $e($zeigt) ?></strong>
              <?php else: ?>
                <span style="color:#a8917a">Tag bleibt buchbar — noch <?= $rest ?> frei</span>
              <?php endif; ?>
            </td>
            <td style="padding:.45rem 0;text-align:right;">
              <form method="post" style="display:inline">
                <input type="hidden" name="manuell_datum" value="<?= $e($datum) ?>">
                <input type="hidden" name="manuell_anzahl" value="0">
                <button type="submit">Freigeben</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
      </div>
    <?php endif; ?>
  </div>

  <div class="manuell" style="margin-top:1.5rem">
    <h2>Google Kalender verbinden</h2>
    <p>
      Einmal einrichten &mdash; danach tr&auml;gt sich jede Anfrage von selbst in deinen
      Google Kalender ein, mit Name, Personenzahl, Angebot, Anlass, E-Mail, Telefon
      und Nachricht. Stornierte Anfragen verschwinden wieder, verschobene wandern
      auf das neue Datum.
    </p>

    <ol class="kal-schritte">
      <li>Kopiere die Adresse unten mit dem Knopf.</li>
      <li>Öffne <strong>calendar.google.com</strong> am Rechner.
          (Am Handy geht das Einrichten nicht &mdash; danach ist der Kalender
          aber auch dort zu sehen.)</li>
      <li>Links unten bei <strong>„Weitere Kalender“</strong> auf das
          <strong>+</strong> klicken.</li>
      <li><strong>„Per URL“</strong> wählen, die Adresse einfügen und auf
          <strong>„Kalender hinzufügen“</strong> klicken.</li>
    </ol>

    <p class="kal-url" id="kal-url"><?= $e($kal_url) ?></p>
    <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.6rem">
      <button type="button" class="gruen" onclick="kalKopieren(this)">Adresse kopieren</button>
      <a href="https://calendar.google.com/calendar/u/0/r/settings/addbyurl"
         target="_blank" rel="noopener noreferrer"
         style="display:inline-block;padding:.55rem 1.2rem;background:#e1d5c2;
                border:1px solid rgba(122,82,48,.3);color:#291b0f;font-size:.78rem;
                text-decoration:none;line-height:1.6">Google Kalender öffnen</a>
    </div>

    <p class="kal-warn">
      <strong>Wichtig:</strong> Die Adresse enthält Namen und Kontaktdaten deiner
      Gäste. Gib sie nicht weiter und stelle den Kalender in Google nicht
      öffentlich.
    </p>
    <p class="kal-warn" style="color:#5e4535">
      Google holt sich abonnierte Kalender in eigenem Takt &mdash; meist alle paar
      Stunden, manchmal erst am nächsten Tag. Eine frische Anfrage steht also
      nicht sofort drin. Wenn du eine <em>sofort</em> im Kalender brauchst, nimm
      bei der Anfrage den Knopf <strong>„In Google Kalender“</strong>.
    </p>
  </div>

  <p class="fuss">
    <?= count($offene) ?> Anfragen für kommende Tage,
    <?= count($vergangen) ?> vergangene.
    <?php if ($vergangen): ?>
      Vergangene Anfragen bleiben gespeichert, blockieren aber keine Plätze mehr.
    <?php endif; ?>
  </p>

</div>
<script>
/* ── Namenszeile auf- und zuklappen ──
   In der Uebersicht steht nur der Name. Erst ein Klick zeigt die
   Angaben und die Knoepfe. Beim Zuklappen gehen auch die
   Mail-Vorlage und das Bearbeiten-Formular dieser Anfrage mit zu —
   sonst blieben sie unsichtbar offen und spraengen beim naechsten
   Aufklappen wieder auf. */
function zeileAuf(rid, erzwingen) {
  const z = document.getElementById(rid + '-d');
  const k = document.getElementById(rid + '-k');
  if (!z) { return; }
  const auf = erzwingen === undefined ? z.hidden : erzwingen;
  z.hidden = !auf;
  if (k) {
    k.classList.toggle('offen', auf);
    k.setAttribute('aria-expanded', auf ? 'true' : 'false');
  }
  if (!auf) {
    ['', '-b'].forEach(function (zusatz) {
      const x = document.getElementById(rid + zusatz);
      if (x) { x.hidden = true; }
    });
  }
}

/* Aufklappen der Mail-Vorlage */
function mailAuf(id) {
  const z = document.getElementById(id);
  zeileAuf(id, true);          // die Angaben darueber mit aufklappen
  z.hidden = false;
  z.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  document.getElementById(id + '-body').focus();
}
function mailZu(id) { document.getElementById(id).hidden = true; }

/* Aufklappen des Bearbeiten-Formulars */
function bearbAuf(id) {
  const z = document.getElementById(id + '-b');
  zeileAuf(id, true);          // die Angaben darueber mit aufklappen
  z.hidden = false;
  z.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  const f = document.getElementById(id + '-b-name');
  if (f) { f.focus(); }
}
function bearbZu(id) { document.getElementById(id + '-b').hidden = true; }

/* Kalenderadresse in die Zwischenablage */
async function kalKopieren(knopf) {
  const text = document.getElementById('kal-url').textContent.trim();
  const fertig = () => {
    const alt = knopf.textContent;
    knopf.textContent = 'Kopiert';
    setTimeout(() => { knopf.textContent = alt; }, 1800);
  };
  try {
    await navigator.clipboard.writeText(text);
    fertig();
  } catch {
    /* Ohne Zwischenablage bleibt das Markieren von Hand — dafuer
       wird der Text wenigstens ausgewaehlt. */
    const bereich = document.createRange();
    bereich.selectNodeContents(document.getElementById('kal-url'));
    const aus = window.getSelection();
    aus.removeAllRanges(); aus.addRange(bereich);
    try { document.execCommand('copy'); fertig(); }
    catch { alert('Kopieren hat nicht geklappt — bitte die Adresse von Hand markieren.'); }
  }
}

/* ── Suche ueber die ganze Seite ──
   Durchsucht die kommenden Tage oben und die vergangenen Anfragen
   unten in einem Durchgang. Es wird nichts nachgeladen: Jede Zeile
   bringt ihren Suchtext in data-such mit, geprueft wird nur diese
   Zeichenkette. Mehrere Woerter muessen alle vorkommen, die
   Reihenfolge ist egal und Gross- und Kleinschreibung auch — so
   findet "koch nathalie" dasselbe wie "Nathalie Koch". */

// Hat die Suche das Archiv aufgeklappt? Dann wird es danach wieder zugemacht.
let archivVonSuche = false;
// Dasselbe fuer die Zeilen, die die Suche aufgeklappt hat.
const vonSuche = new Set();

function allesFiltern() {
  const feld    = document.getElementById('top-suche');
  const eingabe = feld.value.toLowerCase().trim();
  const worte   = eingabe.split(/\s+/).filter(Boolean);
  const passt   = (el) => {
    const heu = el.dataset.such || '';
    return worte.every((w) => heu.indexOf(w) !== -1);
  };

  /* ── kommende Tage ── */
  let treffer = 0;
  document.querySelectorAll('.tag').forEach(function (tag) {
    let sichtbarImTag = 0;
    tag.querySelectorAll('tr.arow').forEach(function (zeile) {
      const ja = worte.length === 0 || passt(zeile);
      zeile.hidden = !ja;
      if (ja) { sichtbarImTag++; }

      /* Die aufklappbaren Zeilen gehoeren zur selben Anfrage. Beim
         Ausblenden muessen sie mit weg — beim Einblenden bleiben sie
         aber zu, sonst springen sie ungefragt auf. */
      const rid = zeile.dataset.rid;
      if (!ja) {
        ['-d', '', '-b'].forEach(function (zusatz) {
          const z = document.getElementById(rid + zusatz);
          if (z) { z.hidden = true; }
        });
        const k = document.getElementById(rid + '-k');
        if (k) { k.classList.remove('offen'); k.setAttribute('aria-expanded', 'false'); }
      } else if (worte.length > 0) {
        /* Beim Suchen die Treffer aufklappen. Sonst sieht man bei
           einer Suche nach Telefonnummer oder Nachricht nur den
           Namen und nicht, warum die Zeile passt. Beim Leeren der
           Suche gehen sie wieder zu. */
        zeileAuf(rid, true);
        vonSuche.add(rid);
      }
    });
    // Ein Tag ohne Treffer verschwindet ganz, sonst bleibt eine leere Hülle stehen
    tag.hidden = worte.length > 0 && sichtbarImTag === 0;
    treffer += sichtbarImTag;
  });

  /* ── vergangene Anfragen ── */
  let alt = 0;
  const liste = document.getElementById('archivliste');
  if (liste) {
    liste.querySelectorAll('.av').forEach(function (eintrag) {
      const ja = worte.length === 0 || passt(eintrag);
      eintrag.hidden = !ja;
      if (ja) { alt++; }
    });
    const kasten = document.querySelector('details.archiv');
    if (kasten) {
      if (worte.length > 0 && alt > 0 && !kasten.open) {
        kasten.open = true; archivVonSuche = true;         // Treffer sollen zu sehen sein
      } else if (worte.length === 0 && archivVonSuche) {
        kasten.open = false; archivVonSuche = false;       // so lassen, wie es vorher war
      }
      kasten.hidden = worte.length > 0 && alt === 0;
    }
    const leer = document.getElementById('archiv-leer');
    if (leer) { leer.hidden = true; }
  }

  /* ── Rueckmeldung ── */
  const zahl = document.getElementById('top-zahl');
  const weg  = document.getElementById('such-weg');
  const kein = document.getElementById('keintreffer');
  weg.hidden = eingabe === '';
  if (eingabe === '') {
    vonSuche.forEach(function (rid) { zeileAuf(rid, false); });
    vonSuche.clear();
    zahl.textContent = '';
    if (kein) { kein.hidden = true; }
  } else {
    const gesamt = treffer + alt;
    zahl.textContent = gesamt === 0
      ? 'kein Treffer'
      : (gesamt === 1 ? '1 Treffer' : gesamt + ' Treffer')
        + (alt > 0 ? ' · davon ' + alt + ' vergangen' : '');
    if (kein) { kein.hidden = gesamt > 0; }
  }
}

function sucheLeeren() {
  const feld = document.getElementById('top-suche');
  feld.value = '';
  allesFiltern();
  feld.focus();
}

// Mit Escape die Suche verwerfen
document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape' && document.activeElement === document.getElementById('top-suche')) {
    sucheLeeren();
  }
});

/* Wurde eine Aenderung abgelehnt, steht das Formular schon offen —
   dann dorthin springen, damit die Meldung nicht ins Leere geht. */
document.addEventListener('DOMContentLoaded', function () {
  const offen = document.querySelector('tr.bearbzeile:not([hidden])');
  if (offen) { offen.scrollIntoView({ block: 'center' }); }
});

/* Vorlage im Webmail oeffnen.
   Ist WEBMAIL_COMPOSE leer, wird das normale Mailprogramm verwendet. */
const WEBMAIL = <?= json_encode(WEBMAIL_COMPOSE) ?>;

function mailOeffnen(id) {
  const to   = document.getElementById(id + '-to').value.trim();
  const sub  = document.getElementById(id + '-sub').value;
  const body = document.getElementById(id + '-body').value;

  if (!to) { alert('Es ist keine Empfängeradresse eingetragen.'); return; }

  const url = WEBMAIL
    ? WEBMAIL.replace('{to}', encodeURIComponent(to))
             .replace('{subject}', encodeURIComponent(sub))
             .replace('{body}', encodeURIComponent(body))
    : 'mailto:' + encodeURIComponent(to)
        + '?subject=' + encodeURIComponent(sub)
        + '&body='    + encodeURIComponent(body);

  window.open(url, '_blank', 'noopener');
}

/* Fallback: Text in die Zwischenablage */
async function mailKopieren(id, knopf) {
  const t = document.getElementById(id + '-body').value;
  const fertig = () => {
    const alt = knopf.textContent;
    knopf.textContent = 'Kopiert';
    setTimeout(() => { knopf.textContent = alt; }, 1600);
  };
  try {
    await navigator.clipboard.writeText(t);
    fertig();
  } catch {
    const f = document.getElementById(id + '-body');
    f.select(); f.setSelectionRange(0, 99999);
    try { document.execCommand('copy'); fertig(); }
    catch { alert('Kopieren hat nicht geklappt — bitte den Text von Hand markieren.'); }
  }
}
</script>
</body>
</html>
