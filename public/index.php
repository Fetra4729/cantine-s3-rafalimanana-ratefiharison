<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Database;

Flight::set('flight.views.path', __DIR__ . '/../views');

// Page d'accueil : formulaire de réservation et liste des réservations.
Flight::route('GET /', function () {
    $pdo = Database::connexion();

    Flight::render('accueil', [
        'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
        'menus' => $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll(),
        'message' => null,        // texte affiché en haut de page
        'type' => 'succes',       // 'succes' ou 'erreur'
        'saisie' => [],           // valeurs à remettre dans le formulaire
        'dateJour' => '2026-03-02',
    ]);
});

// ========================================================================
// Route POST /reserver — NIVEAU 1
// Tâches T1 + T2 réalisées par l'ÉTUDIANT A.
// Tâche T3 (R3 et R4) à compléter par l'ÉTUDIANT B (marquée ci-dessous).
// ========================================================================
Flight::route('POST /reserver', function () {
    $pdo = Database::connexion();
    $donnees = Flight::request()->data->getData();

    $client = $donnees['client'] ?? '';
    $menu = $donnees['menu'] ?? '';
    $couvertsStr = $donnees['couverts'] ?? '';
    $dateDebut = $donnees['date_debut'] ?? '';
    $dateFin = $donnees['date_fin'] ?? '';
    $dateJour = $donnees['date_jour'] ?? '2026-03-02';

    $saisie = [
        'client' => $client,
        'menu' => $menu,
        'couverts' => $couvertsStr,
        'date_debut' => $dateDebut,
        'date_fin' => $dateFin,
        'date_jour' => $dateJour,
    ];

    $message = null;
    $type = 'succes';

    // ---------------- R1 : Saisies correctes ----------------
    $clientTrim = trim($client);

    if (strlen($clientTrim) < 1 || strlen($clientTrim) > 40) {
        $message = 'R1 : Le nom du client doit contenir entre 1 et 40 caractères.';
        $type = 'erreur';
    } elseif (!ctype_digit((string) $couvertsStr)) {
        $message = 'R1 : Le nombre de couverts doit être un entier entre 1 et 50.';
        $type = 'erreur';
    } else {
        $couverts = (int) $couvertsStr;
        if ($couverts < 1 || $couverts > 50) {
            $message = 'R1 : Le nombre de couverts doit être un entier entre 1 et 50.';
            $type = 'erreur';
        } else {
            $stmtMenu = $pdo->prepare('SELECT code FROM menus WHERE code = :menu');
            $stmtMenu->execute([':menu' => $menu]);
            if ($stmtMenu->fetchColumn() === false) {
                $message = 'R1 : Le menu sélectionné n\'existe pas.';
                $type = 'erreur';
            }
        }
    }

    // ---------------- R2 : Dates correctes ----------------
    if ($message === null) {
        $d = function (string $date): bool {
            $dt = DateTime::createFromFormat('!Y-m-d', $date);
            return $dt !== false && $dt->format('Y-m-d') === $date;
        };

        if (!$d($dateDebut) || !$d($dateFin)) {
            $message = 'R2 : Les dates doivent être au format AAAA-MM-JJ et exister réellement.';
            $type = 'erreur';
        } elseif ($dateFin < $dateDebut) {
            $message = 'R2 : La date de fin ne peut pas être avant la date de début.';
            $type = 'erreur';
        } else {
            $date1 = new DateTime($dateDebut);
            $date2 = new DateTime($dateFin);
            $nbJours = (int) $date1->diff($date2)->format('%a') + 1; // premier et dernier compris
            if ($nbJours > 5) {
                $message = 'R2 : La durée maximale est de 5 jours.';
                $type = 'erreur';
            }
        }
    }

    // ========================================================================
    // T3 (ÉTUDIANT B) : R3 et R4
    // ========================================================================

    // ---------------- R3 : Délai de préparation ----------------
    if ($message === null) {
        $dateDebutObj = new DateTime($dateDebut);
        $dateJourObj = new DateTime($dateJour);
        $ecart = (int) $dateJourObj->diff($dateDebutObj)->format('%r%a');
        if ($ecart < 2) {
            $message = 'R3 : Le premier jour doit être au moins 2 jours après la date du jour.';
            $type = 'erreur';
        }
    }

    // ---------------- R4 : Disponibilité ----------------
    if ($message === null) {
        $couvertsDemandes = $couverts;
        $limiteQuotidienne = 120;

        $jour = new DateTime($dateDebut);
        $dateFinObj = new DateTime($dateFin);
        $disponible = true;

        while ($jour <= $dateFinObj) {
            $jourStr = $jour->format('Y-m-d');

            $stmt = $pdo->prepare(
                'SELECT COALESCE(SUM(couverts), 0) FROM reservations
                 WHERE statut = :statut
                   AND date_debut <= :jour
                   AND date_fin >= :jour'
            );
            $stmt->execute([
                ':statut' => 'confirmee',
                ':jour' => $jourStr,
            ]);
            $dejaReserves = (int) $stmt->fetchColumn();

            if ($dejaReserves + $couvertsDemandes > $limiteQuotidienne) {
                $disponible = false;
                break;
            }

            $jour->modify('+1 day');
        }

        if (!$disponible) {
            $message = 'R4 : Pas assez de places disponibles sur toute la période demandée.';
            $type = 'erreur';
        }
    }

    // ---------------- Enregistrement (T1) ----------------
    if ($message === null) {
        $stmt = $pdo->prepare(
            'INSERT INTO reservations
                (client, menu, couverts, date_debut, date_fin, montant, statut, date_reservation)
             VALUES
                (:client, :menu, :couverts, :date_debut, :date_fin, 0, :statut, :date_reservation)'
        );
        $stmt->execute([
            ':client' => $clientTrim,
            ':menu' => $menu,
            ':couverts' => $couverts,
            ':date_debut' => $dateDebut,
            ':date_fin' => $dateFin,
            ':statut' => 'confirmee',
            ':date_reservation' => $dateJour,
        ]);

        $message = 'Réservation enregistrée avec succès.';
        $type = 'succes';
    }

    $reservations = $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll();
    $menus = $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll();

    Flight::render('accueil', [
        'reservations' => $reservations,
        'menus' => $menus,
        'message' => $message,
        'type' => $type,
        'saisie' => $saisie,
        'dateJour' => $dateJour,
    ]);
});

Flight::start();
