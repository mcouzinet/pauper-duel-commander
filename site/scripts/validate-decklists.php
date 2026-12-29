<?php
/**
 * Valide des decklists de content/decklists/ avant publication (CI).
 *
 * Usage, depuis site/ :
 *   php scripts/validate-decklists.php [--base=REF] [--all] fichier.json...
 *
 * Avec --base, une liste dont `cards`, `commander` et `partner` sont identiques
 * à la version de REF n'est pas revalidée : corriger l'auteur ou poser une
 * étiquette sur une liste historique devenue illégale par une annonce reste
 * possible. --all ignore --base et valide tout.
 *
 * Trois contrôles par liste :
 *   1. `cards` en lignes « quantité nom » (après normalisation des fins de
 *      ligne et des espaces de bord), sans le général : un export brut collé
 *      afficherait « (2X2) 117 » comme une carte sur la page publiée.
 *   2. chaque nom (cartes, général, partenaire) égal, à la casse près, au nom
 *      Scryfall ou à sa face avant : le site et le validateur comparent des noms.
 *   3. les règles PDC (DeckValidator), avec la vraie ban list (api/data, générée
 *      par le build) et le vrai Scryfall, via le cache api/cache/scryfall.
 *
 * Toutes les listes sont examinées, et le code de sortie vaut 1 dès qu'une
 * pose problème. Les erreurs vont sur la sortie et dans $GITHUB_STEP_SUMMARY.
 * Besoin du réseau : un Scryfall indisponible fait échouer, jamais passer.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Scryfall limite /cards/named, /search et /collection à 2 requêtes par
// seconde : à 100 ms d'écart, une passe sur toutes les listes récoltait des 429,
// lus comme « carte introuvable ».
define('SCRYFALL_RATE_LIMIT_MS', 700);

require_once __DIR__ . '/../public/api/lib/config.php';

$base  = null;
$all   = false;
$files = array();
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--all') {
        $all = true;
    } elseif (strpos($arg, '--base=') === 0) {
        $base = substr($arg, 7);
    } else {
        $files[] = $arg;
    }
}
if ($all) {
    $base = null;
}

/**
 * La version du fichier dans REF, null s'il n'y existe pas (liste ajoutée).
 */
function base_version($file, $ref) {
    $cmd = 'git -C ' . escapeshellarg(dirname($file)) . ' show '
        . escapeshellarg($ref . ':./' . basename($file)) . ' 2>/dev/null';
    $json = shell_exec($cmd);
    return $json ? json_decode($json, true) : null;
}

/**
 * Les problèmes d'une liste, en français. Vide si elle est publiable.
 */
function check_decklist($deck) {
    if (!is_array($deck) || !isset($deck['commander'], $deck['cards'])) {
        return array('JSON illisible ou sans `commander` / `cards`.');
    }
    $commander = trim((string) $deck['commander']);
    $partner   = trim((string) ($deck['partner'] ?? ''));
    $text      = trim(str_replace("\r\n", "\n", (string) $deck['cards']));
    $problems  = array();

    // 1. Forme « quantité nom ».
    $parsed   = DecklistParser::parse($text);
    $expected = DecklistParser::to_text(DecklistParser::without_commanders($parsed, array($commander, $partner)));
    if ($text !== $expected) {
        $problems[] = "Le champ `cards` doit contenir une ligne « quantité nom » par carte, "
            . "sans le général ni de doublon. Forme attendue, à recoller dans le champ :\n" . $expected;
    }

    // 2. Noms canoniques.
    $written = array_column($parsed, 'name');
    $found   = ScryfallService::get_cards_by_names($written);
    foreach (array_filter(array($commander, $partner)) as $name) {
        $found[strtolower($name)] = ScryfallService::get_card_by_name($name);
        $written[] = $name;
    }
    foreach (array_unique($written) as $name) {
        $card = $found[strtolower($name)] ?? null;
        if (!$card) {
            continue; // Introuvable : la règle 5 le signale plus bas.
        }
        $canonical = array(strtolower($card->name));
        if (isset($card->card_faces[0]->name)) {
            $canonical[] = strtolower($card->card_faces[0]->name);
        }
        if (!in_array(strtolower($name), $canonical, true)) {
            $problems[] = "« $name » n'est pas le nom Scryfall de la carte : écrire « {$card->name} ».";
        }
    }

    // 3. Règles PDC.
    DeckValidator::$locale = 'fr';
    $result = DeckValidator::validate($commander, $partner, $text);
    foreach ($result['errors'] as $error) {
        $message = $error['message'];
        // Les messages du général le nomment déjà.
        if ($error['cards'] && strpos($message, $error['cards'][0]) === false) {
            $message .= ' ' . implode(', ', $error['cards']);
        }
        if (strpos($message, 'introuvable') !== false) {
            // ponytail: ScryfallService ne distingue pas un 429 d'un 404.
            $message .= ' (Si le nom est juste, Scryfall était peut-être saturé : relancer le contrôle.)';
        }
        $problems[] = $message;
    }

    return $problems;
}

$report  = array();
$checked = 0;
try {
    foreach ($files as $file) {
        $deck = json_decode((string) @file_get_contents($file), true);

        if ($base !== null && is_array($deck)) {
            $before = base_version($file, $base);
            $same = is_array($before);
            foreach (array('cards', 'commander', 'partner') as $field) {
                $same = $same && ($before[$field] ?? null) === ($deck[$field] ?? null);
            }
            if ($same) {
                echo "= $file : liste inchangée, non revalidée\n";
                continue;
            }
        }

        $checked++;
        $problems = check_decklist($deck);
        if ($problems) {
            $report[$file] = $problems;
            echo "✗ $file\n";
            foreach ($problems as $p) {
                echo '    - ' . str_replace("\n", "\n      ", $p) . "\n";
            }
        } else {
            echo "✓ $file\n";
        }
    }
} catch (RuntimeException $e) {
    // Ban list introuvable : on refuse, on ne valide jamais sans elle.
    fwrite(STDERR, 'Validation impossible : ' . $e->getMessage() . "\n");
    exit(1);
}

echo "\n$checked liste(s) validée(s), " . count($report) . " refusée(s).\n";

$summary = getenv('GITHUB_STEP_SUMMARY');
if ($summary && $report) {
    $md = "## Decklists refusées\n\n";
    foreach ($report as $file => $problems) {
        $md .= "### `$file`\n\n";
        foreach ($problems as $p) {
            $md .= strpos($p, "\n") === false ? "- $p\n" : "- " . strtok($p, "\n") . "\n\n```\n" . substr($p, strpos($p, "\n") + 1) . "\n```\n";
        }
        $md .= "\n";
    }
    file_put_contents($summary, $md, FILE_APPEND);
}

exit($report ? 1 : 0);
