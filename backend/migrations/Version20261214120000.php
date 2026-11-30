<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, PR 4 : le planning de saison a ses cases de gymnase. Réversible ; les colonnes `is_active` de l'équipe et du
 * gymnase restent, ni lues ni écrites (leur suppression est une étape ultérieure).
 *
 *  1. s'annule si une équipe ou un gymnase a `is_active` faux : la table est nommée, rien n'est posé ;
 *  2. une ligne `plan_venue` par (planning de saison, gymnase de sa saison), cochée, sans fermeture levée ni masque, à
 *     l'identifiant calculé md5(« plan_venue|<plan>|<gymnase> ») — le même que `PlanVenue::socleLineId` ;
 *  3. la copie de chaque version d'un planning de saison (`schedule_state.data`) reçoit la même ligne, au même
 *     identifiant, et ses lignes `Venue` et `Team` perdent la clé `isActive` : une version sans différence avec l'état
 *     vivant avant la conversion n'en a pas après ;
 *  4. s'annule si le nombre de lignes de gymnase des plannings de saison diffère de gymnases × plannings de saison.
 *
 * Le retour retire ces lignes et ces entrées, et rend `isActive` (vrai : l'aller n'en accepte aucun faux) aux gymnases
 * des copies.
 */
final class Version20261214120000 extends AbstractMigration
{
    /** Les copies des versions d'un planning de saison. */
    private const string SEASON_COPIES = 'SELECT s.id, s.data, sc.schedule_plan_id FROM schedule_state s'
        . ' JOIN schedule sc ON sc.id = s.schedule_id JOIN schedule_plan p ON p.id = sc.schedule_plan_id AND p.type = \'SEASON\' ORDER BY s.id';

    /** L'identifiant calculé de la ligne (le même que `PlanVenue::socleLineId`, recopié : une migration ne lit pas le code). */
    private static function lineId(string $planId, string $venueId): string
    {
        $hash = md5('plan_venue|' . $planId . '|' . $venueId);

        return \sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
    }

    public function getDescription(): string
    {
        return 'Une ligne plan_venue cochée par gymnase au planning de saison, à identifiant calculé, portée aussi par la copie de chaque version du planning de saison ; isActive retiré des copies ; s\'annule sur un is_active faux.';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // 1. Garde : aucune équipe, aucun gymnase inactif.
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
              faults text := '';
              n bigint;
            BEGIN
              SELECT COUNT(*) INTO n FROM team WHERE NOT is_active;
              IF n > 0 THEN
                faults := faults || format(' team (%s ligne(s)) ;', n);
              END IF;
              SELECT COUNT(*) INTO n FROM venue WHERE NOT is_active;
              IF n > 0 THEN
                faults := faults || format(' venue (%s ligne(s)) ;', n);
              END IF;
              IF faults <> '' THEN
                RAISE EXCEPTION 'Cases du planning de saison : des lignes ont is_active faux, la migration s''annule et rien n''est posé :%', faults;
              END IF;
            END
            $$
            SQL);

        // 2. Les lignes vivantes.
        $this->addSql(<<<'SQL'
            INSERT INTO plan_venue (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, venue_id, participates, closure_lifted, day_overrides)
            SELECT md5('plan_venue|' || p.id::text || '|' || v.id::text)::uuid, 1, now(), now(), p.club_id, p.season_id, p.id, v.id, true, false, NULL
            FROM schedule_plan p
            JOIN venue v ON v.season_id = p.season_id AND v.club_id = p.club_id
            WHERE p.type = 'SEASON'
              AND NOT EXISTS (SELECT 1 FROM plan_venue l WHERE l.schedule_plan_id = p.id AND l.venue_id = v.id)
            SQL);

        // 3. Les copies des versions du planning de saison.
        /** @var array<string, list<string>> $venuesByPlan */
        $venuesByPlan = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT p.id AS plan_id, v.id AS venue_id FROM schedule_plan p JOIN venue v ON v.season_id = p.season_id AND v.club_id = p.club_id WHERE p.type = \'SEASON\' ORDER BY v.id',
        ) as $row) {
            $venuesByPlan[(string) $row['plan_id']][] = (string) $row['venue_id'];
        }
        foreach ($this->connection->fetchAllAssociative(self::SEASON_COPIES) as $copy) {
            $data = json_decode((string) $copy['data'], true, 512, \JSON_THROW_ON_ERROR);
            if (!\is_array($data)) {
                continue;
            }
            $planId = (string) $copy['schedule_plan_id'];
            $lines = \is_array($data['PlanVenue'] ?? null) ? $data['PlanVenue'] : [];
            foreach ($venuesByPlan[$planId] ?? [] as $venueId) {
                $lines[self::lineId($planId, $venueId)] = ['closureLifted' => false, 'dayOverrides' => null, 'participates' => true, 'venueId' => $venueId];
            }
            ksort($lines, \SORT_STRING);
            $data['PlanVenue'] = $lines;
            foreach (['Venue', 'Team'] as $family) {
                if (\is_array($data[$family] ?? null)) {
                    foreach ($data[$family] as $id => $fields) {
                        if (\is_array($fields)) {
                            unset($fields['isActive']);
                            $data[$family][$id] = $fields;
                        }
                    }
                }
            }
            ksort($data, \SORT_STRING);
            $this->addSql('UPDATE schedule_state SET data = CAST(:data AS json) WHERE id = :id', ['data' => json_encode($data, \JSON_THROW_ON_ERROR), 'id' => (string) $copy['id']]);
        }

        // 4. Le compte : une ligne par (planning de saison, gymnase), ni plus ni moins.
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
              expected bigint;
              found bigint;
            BEGIN
              SELECT COUNT(*) INTO expected FROM schedule_plan p JOIN venue v ON v.season_id = p.season_id AND v.club_id = p.club_id WHERE p.type = 'SEASON';
              SELECT COUNT(*) INTO found FROM plan_venue l JOIN schedule_plan p ON p.id = l.schedule_plan_id WHERE p.type = 'SEASON';
              IF expected <> found THEN
                RAISE EXCEPTION 'Cases du planning de saison : % ligne(s) de gymnase posée(s) pour % attendue(s), la migration s''annule.', found, expected;
              END IF;
            END
            $$
            SQL);
    }

    public function down(Schema $schema): void
    {
        foreach ($this->connection->fetchAllAssociative(self::SEASON_COPIES) as $copy) {
            $data = json_decode((string) $copy['data'], true, 512, \JSON_THROW_ON_ERROR);
            if (!\is_array($data)) {
                continue;
            }
            if (\array_key_exists('PlanVenue', $data)) {
                $data['PlanVenue'] = [];
            }
            if (\is_array($data['Venue'] ?? null)) {
                foreach ($data['Venue'] as $id => $fields) {
                    if (\is_array($fields)) {
                        $fields['isActive'] = true;
                        ksort($fields, \SORT_STRING);
                        $data['Venue'][$id] = $fields;
                    }
                }
            }
            $this->addSql('UPDATE schedule_state SET data = CAST(:data AS json) WHERE id = :id', ['data' => json_encode($data, \JSON_THROW_ON_ERROR), 'id' => (string) $copy['id']]);
        }
        $this->addSql('DELETE FROM plan_venue l USING schedule_plan p WHERE p.id = l.schedule_plan_id AND p.type = \'SEASON\'');
    }
}
