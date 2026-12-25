<?php
// Oria Studio : reçoit le formulaire de contact et l'envoie par e-mail.
// Répond toujours en JSON : {"ok": true} si l'e-mail est parti, {"ok": false} sinon.

declare(strict_types=1);

const DESTINATAIRE = 'contact@oria-studio.fr';
const EXPEDITEUR = 'contact@oria-studio.fr'; // doit être une adresse du domaine du site
const FORMULES = ['Audit gratuit', 'Pack essentiel', 'Pack content', 'Pack digital lover', 'Site sur devis', 'Je ne sais pas encore'];
const ENVOIS_MAX_PAR_HEURE = 5;

function repondre(int $code, bool $ok): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => $ok]);
    exit;
}

// Lit un champ. Sur une seule ligne, les retours à la ligne sont retirés :
// ils permettraient d'ajouter des en-têtes à l'e-mail.
function champ(string $nom, int $max, bool $multiligne = false): string
{
    $valeur = $_POST[$nom] ?? '';
    if (!is_string($valeur) || !mb_check_encoding($valeur, 'UTF-8')) {
        repondre(422, false);
    }
    $valeur = $multiligne
        ? str_replace(["\r\n", "\r"], "\n", $valeur)
        : preg_replace('/[\x00-\x1F\x7F]+/', ' ', $valeur);
    $valeur = trim($valeur);
    if (mb_strlen($valeur) > $max) {
        repondre(422, false);
    }
    return $valeur;
}

// Limite le nombre d'envois par visiteur. L'adresse IP n'est gardée que hachée.
function tropDEnvois(): bool
{
    $fichier = sys_get_temp_dir() . '/oria-contact-' . hash('sha256', __DIR__ . ($_SERVER['REMOTE_ADDR'] ?? ''));
    $f = @fopen($fichier, 'c+');
    if (!$f) {
        return false;
    }
    flock($f, LOCK_EX);
    $recents = array_filter(
        explode("\n", (string) stream_get_contents($f)),
        fn(string $t): bool => (int) $t > time() - 3600
    );
    $trop = count($recents) >= ENVOIS_MAX_PAR_HEURE;
    if (!$trop) {
        $recents[] = (string) time();
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, implode("\n", $recents));
    }
    fclose($f);
    return $trop;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    repondre(405, false);
}

// Champ caché aux visiteurs : seul un robot le remplit.
if (champ('ne_pas_remplir', 200) !== '') {
    repondre(422, false);
}

$nom = champ('nom', 100);
$commerce = champ('commerce', 150);
$email = champ('email', 200);
$formule = champ('formule', 50);
$message = champ('message', 5000, true);

if ($nom === '' || $commerce === '' || $message === ''
    || !filter_var($email, FILTER_VALIDATE_EMAIL)
    || !in_array($formule, FORMULES, true)) {
    repondre(422, false);
}

if (tropDEnvois()) {
    repondre(429, false);
}

$corps = "Nom : $nom\nCommerce : $commerce\nE-mail : $email\nFormule : $formule\n\n$message\n";

$envoye = mail(
    DESTINATAIRE,
    mb_encode_mimeheader("Demande de devis · $commerce", 'UTF-8', 'B', "\r\n"),
    chunk_split(base64_encode($corps)),
    [
        'From' => 'Site Oria Studio <' . EXPEDITEUR . '>',
        'Reply-To' => $email,
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => 'base64',
    ],
    '-f' . EXPEDITEUR
);

if (!$envoye) {
    error_log('contact.php : le serveur a refusé l\'e-mail');
}
repondre($envoye ? 200 : 500, $envoye);
