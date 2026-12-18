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
// Tâche T5 (ÉTUDIANT B) : calcul du montant (R5, R6, R7) — une fonction à part.
// ========================================================================

/**
 * Calcule le montant d'une réservation en Ariary (entier).
 *
 * Ordre : base (R5) → majoration express (R5) → remise grand groupe (R6) → arrondi (R7).
 * - repas = couverts par jour × nombre de jours (premier et dernier compris)
 * - base = repas × prix du couvert (table menus)
 * - écart (jours) entre date du jour et premier jour de la réservation
 *   écart 2 à 4 jours : majoration de 10 % du prix de base
 *   écart >= 5 jours : pas de majoration
 * - si repas >= 100 : remise de 10 % du montant après majoration
 * - arrondi à la centaine d'Ariary supérieure (déjà rond = inchangé)
 *
 * @return int montant en Ariary
 */
function calculerMontant(PDO $pdo, string $menu, int $couverts, string $dateDebut, string $dateFin, string $dateJour): int
{
    $stmt = $pdo->prepare('SELECT prix FROM menus WHERE code = :code');
    $stmt->execute([':code' => $menu]);
    $prixCouverts = (int) $stmt->fetchColumn();

    $date1 = new DateTime($dateDebut);
    $date2 = new DateTime($dateFin);
    $nbJours = (int) $date1->diff($date2)->format('%a') + 1; // premier et dernier compris

    $repas = $couverts * $nbJours;

    // R5 : prix de base + majoration express (écart de 2 à 4 jours)
    $montant = $repas * $prixCouverts;
    $dateJourObj = new DateTime($dateJour);
    $ecart = (int) $dateJourObj->diff($date1)->format('%r%a');
    if ($ecart >= 2 && $ecart <= 4) {
        $montant += intdiv($montant * 10, 100); // +10 %, division entière
    }

    // R6 : remise grand groupe (repas >= 100)
    if ($repas >= 100) {
        $montant -= intdiv($montant * 10, 100); // -10 %, division entière
    }

    // R7 : arrondi à la centaine d'Ariary supérieure
    $reste = $montant % 100;
    if ($reste !== 0) {
        $montant = $montant - $reste + 100;
    }

    return $montant;
}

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
    // T3 (ÉTUDIANT B) : à insérer ici
    // - R3 : délai de préparation (date_debut >= date_jour + 2 jours)
    // - R4 : disponibilité (<= 120 couverts par jour, réservations confirmées seulement)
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

    // ---------------- Enregistrement (T5 : calcul du montant R5, R6, R7) ----------------
    if ($message === null) {
        $montant = calculerMontant($pdo, $menu, $couverts, $dateDebut, $dateFin, $dateJour);

        $stmt = $pdo->prepare(
            'INSERT INTO reservations
                (client, menu, couverts, date_debut, date_fin, montant, statut, date_reservation)
             VALUES
                (:client, :menu, :couverts, :date_debut, :date_fin, :montant, :statut, :date_reservation)'
        );
        $stmt->execute([
            ':client' => $clientTrim,
            ':menu' => $menu,
            ':couverts' => $couverts,
            ':date_debut' => $dateDebut,
            ':date_fin' => $dateFin,
            ':montant' => $montant,
            ':statut' => 'confirmee',
            ':date_reservation' => $dateJour,
        ]);

        $message = 'Réservation enregistrée avec succès. Montant : ' . number_format((int) $montant, 0, '', ' ') . ' Ar.';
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

// ========================================================================
// Tâche T6 (ÉTUDIANT A) : route POST /annuler/@id et règle R8 — NIVEAU 2
// ========================================================================
Flight::route('POST /annuler/@id', function (string $id) {
    $pdo = Database::connexion();
    $donnees = Flight::request()->data->getData();
    $dateJour = $donnees['date_jour'] ?? '2026-03-02';

    $message = null;
    $type = 'succes';

    // Récupérer la réservation concernée
    $stmt = $pdo->prepare('SELECT * FROM reservations WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $reservation = $stmt->fetch();

    // Numéro inconnu
    if ($reservation === false) {
        $message = 'R8 : Numéro de réservation inconnu.';
        $type = 'erreur';
    }
    // Déjà annulée
    elseif ($reservation['statut'] === 'annulee') {
        $message = 'R8 : Cette réservation est déjà annulée.';
        $type = 'erreur';
    }
    else {
        // Écart en jours entre la date du jour et le premier jour de la réservation
        $dateDebutObj = new DateTime($reservation['date_debut']);
        $dateJourObj = new DateTime($dateJour);
        $ecart = (int) $dateJourObj->diff($dateDebutObj)->format('%r%a');

        // La réservation a déjà commencé : annulation refusée
        if ($ecart < 0) {
            $message = 'R8 : La réservation a déjà commencé, annulation refusée.';
            $type = 'erreur';
        }
        else {
            // Pourcentage de remboursement selon l'écart
            if ($ecart >= 7) {
                $pourcentage = 100;
            } elseif ($ecart >= 3) {
                $pourcentage = 50;
            } else {
                $pourcentage = 0; // 0 à 2 jours
            }

            $remboursement = intdiv($reservation['montant'] * $pourcentage, 100);

            $stmtUpdate = $pdo->prepare(
                'UPDATE reservations
                 SET statut = :statut,
                     date_annulation = :date_annulation,
                     remboursement = :remboursement
                 WHERE id = :id'
            );
            $stmtUpdate->execute([
                ':statut' => 'annulee',
                ':date_annulation' => $dateJour,
                ':remboursement' => $remboursement,
                ':id' => $id,
            ]);

            $message = 'Annulation acceptée. Remboursement : ' . number_format((int) $remboursement, 0, '', ' ') . ' Ar (' . $pourcentage . ' %).';
            $type = 'succes';
        }
    }

    $reservations = $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll();
    $menus = $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll();

    Flight::render('accueil', [
        'reservations' => $reservations,
        'menus' => $menus,
        'message' => $message,
        'type' => $type,
        'saisie' => [],
        'dateJour' => $dateJour,
    ]);
});

Flight::start();
