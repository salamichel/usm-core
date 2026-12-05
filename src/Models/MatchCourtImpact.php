<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

class MatchCourtImpact
{
    /**
     * Retourne tous les impacts enregistrés pour un match donné.
     */
    public static function findByMatchId(int $matchId): array
    {
        try {
            $stmt = Database::get()->prepare(
                "SELECT id, match_id, training_id, courts_deducted, previous_statut, auto_cancelled, created_at, updated_at
                 FROM match_court_impacts
                 WHERE match_id = ?
                 ORDER BY id ASC"
            );
            $stmt->execute([$matchId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Retourne tous les impacts enregistrés visant un entraînement donné.
     */
    public static function findByTrainingId(int $trainingId): array
    {
        try {
            $stmt = Database::get()->prepare(
                "SELECT id, match_id, training_id, courts_deducted, previous_statut, auto_cancelled, created_at, updated_at
                 FROM match_court_impacts
                 WHERE training_id = ?
                 ORDER BY id ASC"
            );
            $stmt->execute([$trainingId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Enregistre ou met à jour l'impact d'un match sur un entraînement de façon idempotente.
     */
    public static function record(
        int $matchId,
        int $trainingId,
        int $courtsDeducted,
        ?string $previousStatut = null,
        bool $autoCancelled = false
    ): void {
        try {
            $stmt = Database::get()->prepare(
                "INSERT INTO match_court_impacts (match_id, training_id, courts_deducted, previous_statut, auto_cancelled)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    courts_deducted = VALUES(courts_deducted),
                    previous_statut = VALUES(previous_statut),
                    auto_cancelled = VALUES(auto_cancelled)"
            );
            $stmt->execute([
                $matchId,
                $trainingId,
                max(0, $courtsDeducted),
                $previousStatut,
                $autoCancelled ? 1 : 0,
            ]);
        } catch (\Throwable) {
            // Table absente en environnement non migré : ne pas bloquer l'enregistrement du match
        }
    }

    /**
     * Supprime tous les impacts mémorisés pour un match donné.
     */
    public static function deleteByMatchId(int $matchId): void
    {
        try {
            $stmt = Database::get()->prepare("DELETE FROM match_court_impacts WHERE match_id = ?");
            $stmt->execute([$matchId]);
        } catch (\Throwable) {
            // Ignorer si la table n'existe pas encore
        }
    }
}
