<?php

declare(strict_types=1);

namespace App\Services\Agenda;

use App\Core\ExternalDatabase;
use App\Models\MatchCourtImpact;
use App\Services\Logger;
use PDO;

/**
 * Gère la déduction automatique des terrains d'entraînement lors de l'ajout,
 * la modification ou la suppression d'un match sur le même lieu et créneau horaire.
 */
class CourtAllocationService
{
    public static function isMatchEvent(string $manifestationTypee): bool
    {
        return stripos($manifestationTypee, 'Match') !== false;
    }

    public static function isTrainingEvent(string $manifestationTypee): bool
    {
        return stripos($manifestationTypee, 'Entra') !== false;
    }

    /**
     * Un match en statut Confirmé ou Provisoire consomme des terrains.
     * Seul un match Annulé libère les terrains.
     */
    public static function isActiveMatchStatus(?string $statut): bool
    {
        return !str_contains((string)$statut, 'Annulé');
    }

    /**
     * Calcule les timestamps [début, fin] d'une manifestation à partir de sa date et sa durée.
     *
     * @return array{0: int, 1: int}
     */
    public static function parseEventRange(string $dateStr, ?string $durationStr): array
    {
        $normalized = str_replace('T', ' ', trim($dateStr));
        if ($normalized === '') {
            return [0, 0];
        }
        if (strlen($normalized) === 16) {
            $normalized .= ':00';
        }

        $start = strtotime($normalized);
        if ($start === false) {
            return [0, 0];
        }

        $hours = 2;
        $minutes = 0;
        $dur = trim((string)($durationStr ?? ''));

        if ($dur !== '') {
            if (str_contains($dur, 'h')) {
                $parts = explode('h', $dur, 2);
                $hours = (int)($parts[0] ?? 2);
                $minutes = isset($parts[1]) && $parts[1] !== '' ? (int)$parts[1] : 0;
            } elseif (str_contains($dur, 'm')) {
                $hours = 0;
                $minutes = (int)str_replace('m', '', $dur);
            }
        }

        $end = strtotime("+{$hours} hour +{$minutes} minute", $start);
        if ($end === false || $end <= $start) {
            $end = $start + 7200;
        }

        return [$start, $end];
    }

    /**
     * Vérifie un chevauchement strict entre deux créneaux horaires.
     * Deux créneaux adjacents (ex: 18h-19h30 puis 19h30-21h) ne se chevauchent pas.
     *
     * @param array{0: int, 1: int} $rangeA
     * @param array{0: int, 1: int} $rangeB
     */
    public static function rangesOverlap(array $rangeA, array $rangeB): bool
    {
        if ($rangeA[0] <= 0 || $rangeB[0] <= 0) {
            return false;
        }

        return $rangeA[0] < $rangeB[1] && $rangeB[0] < $rangeA[1];
    }

    /**
     * Recherche les entraînements simultanés sur le même lieu pour un créneau donné.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function findOverlappingTrainings(
        string $dateStr,
        ?string $durationStr,
        string $location,
        ?int $excludeMatchId = null,
        int $matchCourts = 1
    ): array {
        $location = trim($location);
        $matchRange = self::parseEventRange($dateStr, $durationStr);
        if ($location === '' || $matchRange[0] <= 0) {
            return [];
        }

        $normalizedDate = str_replace('T', ' ', trim($dateStr));
        if (strlen($normalizedDate) === 16) {
            $normalizedDate .= ':00';
        }

        $existingImpacts = [];
        if ($excludeMatchId !== null && $excludeMatchId > 0) {
            foreach (MatchCourtImpact::findByMatchId($excludeMatchId) as $imp) {
                $existingImpacts[(int)$imp['training_id']] = $imp;
            }
        }

        try {
            $db = ExternalDatabase::get();
            $stmt = $db->prepare(
                "SELECT id_manifestation, `ManifestationTypée`, `Date`, `Durée_créneau`, Lieu, Nombre_terrain, Statut
                 FROM Manifestation
                 WHERE `Date` >= DATE_SUB(?, INTERVAL 1 DAY)
                   AND `Date` <= DATE_ADD(?, INTERVAL 1 DAY)
                   AND LOWER(TRIM(Lieu)) = LOWER(TRIM(?))
                   AND `ManifestationTypée` LIKE '%Entra%'
                   AND id_manifestation != ?
                 ORDER BY `Date` ASC, id_manifestation ASC"
            );
            $stmt->execute([
                $normalizedDate,
                $normalizedDate,
                $location,
                $excludeMatchId ?? 0,
            ]);
            $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            Logger::errors()->error('CourtAllocationService::findOverlappingTrainings failed', [
                'error' => $e->getMessage(),
            ]);
            return [];
        }

        $matches = [];
        $hasPreviousImpact = false;
        $bestIndex = null;
        $bestCourts = 0;

        foreach ($candidates as $row) {
            $tid = (int)$row['id_manifestation'];
            $statut = (string)($row['Statut'] ?? '');
            $wasImpacted = isset($existingImpacts[$tid]);

            if (str_contains($statut, 'Annulé') && !$wasImpacted) {
                continue;
            }

            $candRange = self::parseEventRange((string)$row['Date'], $row['Durée_créneau'] ?? null);
            if (!self::rangesOverlap($matchRange, $candRange)) {
                continue;
            }

            $currentCourts = (int)($row['Nombre_terrain'] ?? 0);
            $previousDeducted = $wasImpacted ? (int)$existingImpacts[$tid]['courts_deducted'] : 0;
            $availableCourts = $currentCourts + $previousDeducted;

            // Ignorer un entraînement déjà à 0 terrain qui n'était pas impacté par ce match
            if ($availableCourts <= 0 && !$wasImpacted) {
                continue;
            }

            $courtsNeeded = max(0, $matchCourts);
            $projectedCourts = max(0, $availableCourts - $courtsNeeded);
            $willAutoCancel = ($availableCourts > 0 && $projectedCourts === 0);

            $dateObj = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$row['Date'])
                ?: \DateTimeImmutable::createFromFormat('Y-m-d', substr((string)$row['Date'], 0, 10));

            $timeRange = date('H\hi', $candRange[0]) . ' - ' . date('H\hi', $candRange[1]);

            $idx = count($matches);
            $matches[] = [
                'id'               => $tid,
                'titre'            => EventNormalizer::extractTitle((string)$row['ManifestationTypée']),
                'date_display'     => $dateObj ? EventNormalizer::formatDateDisplay($dateObj) : (string)$row['Date'],
                'time_range'       => $timeRange,
                'lieu'             => (string)$row['Lieu'],
                'statut'           => $wasImpacted && !empty($existingImpacts[$tid]['previous_statut'])
                    ? (string)$existingImpacts[$tid]['previous_statut']
                    : $statut,
                'available_courts' => $availableCourts,
                'projected_courts' => $projectedCourts,
                'will_auto_cancel' => $willAutoCancel,
                'already_impacted' => $wasImpacted,
                'recommended'      => $wasImpacted,
            ];

            if ($wasImpacted) {
                $hasPreviousImpact = true;
            } elseif ($availableCourts > $bestCourts) {
                $bestCourts = $availableCourts;
                $bestIndex = $idx;
            }
        }

        if (!$hasPreviousImpact && $bestIndex !== null) {
            $matches[$bestIndex]['recommended'] = true;
        }

        return $matches;
    }

    /**
     * Restitue les terrains précédemment retirés par ce match (et réactive un entraînement auto-annulé).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function revertMatchImpact(int $matchId): array
    {
        if ($matchId <= 0) {
            return [];
        }

        $impacts = MatchCourtImpact::findByMatchId($matchId);
        if (empty($impacts)) {
            return [];
        }

        $db = ExternalDatabase::get();
        $reverted = [];

        foreach ($impacts as $impact) {
            $trainingId = (int)$impact['training_id'];
            $courtsDeducted = (int)$impact['courts_deducted'];
            $autoCancelled = ((int)$impact['auto_cancelled'] === 1);
            $previousStatut = !empty($impact['previous_statut']) ? (string)$impact['previous_statut'] : 'Confirmé';

            $training = EventRepository::findEventRaw($trainingId);
            if (!$training) {
                continue;
            }

            $currentCourts = (int)($training['Nombre_terrain'] ?? 0);
            $newCourts = $currentCourts + $courtsDeducted;
            $currentStatut = (string)($training['Statut'] ?? '');
            $reactivated = false;

            if ($autoCancelled && str_contains($currentStatut, 'Annulé')) {
                $stmt = $db->prepare(
                    "UPDATE Manifestation SET Nombre_terrain = ?, Statut = ? WHERE id_manifestation = ?"
                );
                $stmt->execute([$newCourts, $previousStatut, $trainingId]);
                $reactivated = true;
            } else {
                $stmt = $db->prepare(
                    "UPDATE Manifestation SET Nombre_terrain = ? WHERE id_manifestation = ?"
                );
                $stmt->execute([$newCourts, $trainingId]);
            }

            $titre = EventNormalizer::extractTitle((string)($training['ManifestationTypée'] ?? ''));
            $reverted[] = [
                'id'              => $trainingId,
                'titre'           => $titre,
                'restored_courts' => $courtsDeducted,
                'new_courts'      => $newCourts,
                'reactivated'     => $reactivated,
            ];

            Logger::audit()->info('Restored training courts after match update/cancellation/deletion', [
                'match_id'        => $matchId,
                'training_id'     => $trainingId,
                'restored_courts' => $courtsDeducted,
                'new_courts'      => $newCourts,
                'reactivated'     => $reactivated,
            ]);
        }

        MatchCourtImpact::deleteByMatchId($matchId);

        return $reverted;
    }

    /**
     * Applique de façon idempotente la déduction de terrains sur les entraînements simultanés.
     * Restitue toujours l'impact précédent avant d'appliquer le nouvel impact.
     *
     * @param int[]|null $selectedTrainingIds IDs confirmés depuis le formulaire, ou null pour auto-sélectionner le recommandé
     * @return array{reverted: array, impacted: array, auto_cancelled: array}
     */
    public static function applyMatchImpact(int $matchId, array $matchData, ?array $selectedTrainingIds = null): array
    {
        $reverted = self::revertMatchImpact($matchId);

        $type = (string)($matchData['manifestation_type'] ?? $matchData['ManifestationTypée'] ?? '');
        $statut = (string)($matchData['statut'] ?? $matchData['Statut'] ?? 'Confirmé');
        $courts = (int)($matchData['nombre_terrain'] ?? $matchData['Nombre_terrain'] ?? 1);
        $date = (string)($matchData['date'] ?? $matchData['Date'] ?? '');
        $duration = (string)($matchData['duration'] ?? $matchData['Durée_créneau'] ?? '2h');
        $location = (string)($matchData['location'] ?? $matchData['Lieu'] ?? $matchData['lieu'] ?? '');

        if (
            $matchId <= 0
            || !self::isMatchEvent($type)
            || !self::isActiveMatchStatus($statut)
            || $courts <= 0
            || trim($location) === ''
            || trim($date) === ''
        ) {
            return [
                'reverted'       => $reverted,
                'impacted'       => [],
                'auto_cancelled' => [],
            ];
        }

        $overlapping = self::findOverlappingTrainings($date, $duration, $location, null, $courts);
        if (empty($overlapping)) {
            return [
                'reverted'       => $reverted,
                'impacted'       => [],
                'auto_cancelled' => [],
            ];
        }

        $targets = [];
        if ($selectedTrainingIds !== null) {
            $wanted = array_map('intval', $selectedTrainingIds);
            foreach ($overlapping as $item) {
                if (in_array((int)$item['id'], $wanted, true)) {
                    $targets[] = $item;
                }
            }
        } else {
            foreach ($overlapping as $item) {
                if (!empty($item['recommended'])) {
                    $targets[] = $item;
                    break;
                }
            }
        }

        if (empty($targets)) {
            return [
                'reverted'       => $reverted,
                'impacted'       => [],
                'auto_cancelled' => [],
            ];
        }

        $db = ExternalDatabase::get();
        $impacted = [];
        $autoCancelled = [];

        foreach ($targets as $target) {
            $tid = (int)$target['id'];
            $raw = EventRepository::findEventRaw($tid);
            if (!$raw) {
                continue;
            }

            $currentCourts = (int)($raw['Nombre_terrain'] ?? 0);
            if ($currentCourts <= 0) {
                continue;
            }

            $deducted = min($currentCourts, $courts);
            $newCourts = $currentCourts - $deducted;
            $previousStatut = (string)($raw['Statut'] ?? 'Confirmé');
            $shouldCancel = ($newCourts === 0);

            if ($shouldCancel) {
                $stmt = $db->prepare(
                    "UPDATE Manifestation SET Nombre_terrain = 0, Statut = 'Annulé' WHERE id_manifestation = ?"
                );
                $stmt->execute([$tid]);
            } else {
                $stmt = $db->prepare(
                    "UPDATE Manifestation SET Nombre_terrain = ? WHERE id_manifestation = ?"
                );
                $stmt->execute([$newCourts, $tid]);
            }

            MatchCourtImpact::record($matchId, $tid, $deducted, $previousStatut, $shouldCancel);

            $titre = EventNormalizer::extractTitle((string)($raw['ManifestationTypée'] ?? ''));
            $impactInfo = [
                'id'         => $tid,
                'titre'      => $titre,
                'deducted'   => $deducted,
                'new_courts' => $newCourts,
                'cancelled'  => $shouldCancel,
            ];
            $impacted[] = $impactInfo;

            if ($shouldCancel) {
                $autoCancelled[] = $impactInfo;
                try {
                    $fullEvent = EventRepository::getEventById($tid);
                    if ($fullEvent) {
                        EventNotificationService::sendCancellationNotifications($fullEvent);
                    }
                } catch (\Throwable $e) {
                    Logger::errors()->error('Failed to send training auto-cancellation notification', [
                        'match_id'    => $matchId,
                        'training_id' => $tid,
                        'error'       => $e->getMessage(),
                    ]);
                }
            }

            Logger::audit()->info('Deducted training courts due to overlapping match', [
                'match_id'       => $matchId,
                'training_id'    => $tid,
                'deducted'       => $deducted,
                'new_courts'     => $newCourts,
                'auto_cancelled' => $shouldCancel,
            ]);
        }

        return [
            'reverted'       => $reverted,
            'impacted'       => $impacted,
            'auto_cancelled' => $autoCancelled,
        ];
    }

    /**
     * Formate un résumé lisible des ajustements effectués pour les messages flash.
     *
     * @param array{reverted?: array, impacted?: array, auto_cancelled?: array} $result
     */
    public static function formatFlashSummary(array $result): string
    {
        $parts = [];
        $impactedIds = array_map(static fn(array $i): int => (int)$i['id'], $result['impacted'] ?? []);

        foreach ($result['impacted'] ?? [] as $item) {
            if (!empty($item['cancelled'])) {
                $parts[] = sprintf(
                    '« %s » passé à 0 terrain → statut Annulé et inscrits notifiés.',
                    $item['titre']
                );
            } else {
                $parts[] = sprintf(
                    '« %s » : -%d terrain (%d restant%s).',
                    $item['titre'],
                    (int)$item['deducted'],
                    (int)$item['new_courts'],
                    (int)$item['new_courts'] > 1 ? 's' : ''
                );
            }
        }

        foreach ($result['reverted'] ?? [] as $item) {
            if (in_array((int)$item['id'], $impactedIds, true)) {
                continue;
            }
            $suffix = !empty($item['reactivated']) ? ' et réactivé' : '';
            $parts[] = sprintf(
                '« %s » : +%d terrain restitué (%d terrain%s%s).',
                $item['titre'],
                (int)$item['restored_courts'],
                (int)$item['new_courts'],
                (int)$item['new_courts'] > 1 ? 's' : '',
                $suffix
            );
        }

        return implode(' ', $parts);
    }
}
