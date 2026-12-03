<?php

declare(strict_types=1);

namespace App\OpenApi\PathContributor;

use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\Model\Response;
use App\OpenApi\CustomPathContributor;
use App\OpenApi\OpenApiSchemas;

/**
 * Custom `#[Route]`s that API Platform does not cover on its own — declared here so
 * `/api/docs` and the snapshot document the full contract.
 */
final readonly class UncoveredCustomPaths implements CustomPathContributor
{
    public function __construct(private OpenApiSchemas $schemas) {}

    public function contribute(Paths $paths): void
    {
        foreach ($this->uncoveredCustomPaths() as $path => $pathItem) {
            $paths->addPath($path, $pathItem);
        }
    }

    /**
     * Ce qu'une validation du planning de saison change (lot 5), commun à `validate-impact` et `pending-impact`.
     *
     * @return array<string, array<string, mixed>>
     */
    private function validationImpactProperties(): array
    {
        return [
            'changes' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'family' => ['type' => 'string', 'description' => 'Short name of the changed family (e.g. TeamCoach ; ScheduleSlotTemplate = moved sessions)'],
                    'count' => ['type' => 'integer', 'description' => 'Rows added, removed or changed'],
                    'cold' => ['type' => 'boolean', 'description' => 'A cold change (always false for moved sessions); no period plan is ever deleted'],
                    'structure' => ['type' => 'boolean', 'description' => 'A change of the club structure (team, venue, main coach, coach-player): once validated, the period plans where its team or venue is checked read "the club structure changed: this plan needs a review"'],
                ],
            ]],
            'changesToken' => ['type' => 'string', 'description' => 'Token of what is announced (the changed families and the coach changes), to send back as confirmChanges to apply-pending-changes'],
            'coachChanges' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'teamId' => ['type' => 'string'],
                    'teamName' => ['type' => 'string'],
                    'coachId' => ['type' => ['string', 'null'], 'description' => 'The main coach who will hold the team sessions; null when the team has no main coach any more'],
                    'coachName' => ['type' => ['string', 'null']],
                    'sessions' => ['type' => 'integer', 'description' => 'Sessions of the team whose coach will change'],
                ],
            ]],
        ];
    }

    /**
     * P4-47 — les routes `#[Route]` custom qui n'apparaissaient nulle part dans le contrat.
     *
     * ⚑ Une route absente d'OpenAPI n'existe pour personne : le frontend écrit ses types à
     * partir de ce contrat, et un agent qui planifie le lit comme la vérité. Ces 18-là
     * étaient invisibles alors qu'elles portent des gestes centraux — valider un planning,
     * régénérer, réordonner les équipes, approuver une adhésion.
     *
     * ⚠ Les codes de réponse sont relevés DANS les contrôleurs, pas devinés : c'est la
     * moitié utile de la documentation d'une route. Une entrée qui annonce un 200 là où le
     * serveur rend 409 est pire que pas d'entrée — elle est crue.
     *
     * @return array<string, PathItem>
     */
    private function uncoveredCustomPaths(): array
    {
        $unauthorized = new Response('Unauthorized');
        $notFound = new Response('Resource not found');

        return [
            '/api/health' => new PathItem(get: new Operation(
                operationId: 'getApiHealth',
                tags: ['Ops'],
                responses: ['200' => new Response('Service is up (public, no authentication)')],
                summary: 'Liveness probe',
            )),
            '/api/schedules/{id}/validate' => new PathItem(post: new Operation(
                operationId: 'postApiScheduleValidate',
                tags: ['Schedules'],
                responses: [
                    '200' => new Response('Version pointed as the plan in force; COMPLETED siblings are archived; a season version validated while another one is in force adopts what waits, without moving a session'),
                    '401' => $unauthorized,
                    '409' => new Response('The schedule is not COMPLETED, not the loaded version, or a sibling is generating'),
                ],
                summary: 'Point this version as the plan in force (no body; no period plan is deleted)',
            )),
            '/api/schedules/{id}/validate-impact' => new PathItem(get: new Operation(
                operationId: 'getApiScheduleValidateImpact',
                tags: ['Schedules'],
                responses: [
                    '200' => $this->schemas->jsonResponse('What validating this version changes: the matches that lose their venue, the cold settings of the working state of the day that differ from the version in force, family by family (moved sessions for information), the main coach who will hold the sessions of a team whose main coach changes, and the token of the list. No period plan is deleted. Same houses as the validation trigger — read-only, open to any member.', [
                        'type' => 'object',
                        'properties' => [
                            'orphanedFixtures' => ['type' => 'integer', 'description' => 'Home matches that will go back to « à placer » on validation'],
                            'declaredOrphanedFixtures' => ['type' => 'integer', 'description' => 'Subset already declared to the federation (SUBMITTED/VALIDATED) — to re-submit'],
                            ...$this->validationImpactProperties(),
                        ],
                    ]),
                    '401' => $unauthorized,
                    '403' => new Response('Version belongs to another club'),
                    '404' => $notFound,
                ],
                summary: 'Venue-loss impact of validating this version (read-only, open to any member)',
            )),
            '/api/schedules/{id}/rework' => new PathItem(post: new Operation(
                operationId: 'postApiScheduleRework',
                tags: ['Schedules'],
                responses: [
                    '201' => $this->schemas->jsonResponse('A work copy of the version in force, season or period (its sessions, frozen input and settings copy) is now the loaded version of the plan. The version in force stays in force until the copy is validated; pending changes are kept.', [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string', 'description' => 'The work copy id'],
                        ],
                    ]),
                    '401' => $unauthorized,
                    '404' => $notFound,
                    '409' => new Response('Not the version in force of its plan, or a generation is running (code=generation_in_progress)'),
                ],
                summary: 'Rework a validated plan: copy its version in force into a loaded work version',
            )),
            '/api/schedule_plans/{id}/pending-changes' => new PathItem(get: new Operation(
                operationId: 'getApiSchedulePlanPendingChanges',
                tags: ['Schedules'],
                responses: [
                    '200' => $this->schemas->jsonResponse('The review banner of any plan, season or period: what is to review (the club structure changed, or a setting of the validated season plan differs from the copy of its version in force), which gestures are open, and whether a work version is loaded. The changed families concern the validated season plan only. Read-only, open to members.', [
                        'type' => 'object',
                        'properties' => [
                            'pending' => ['type' => 'boolean', 'description' => 'Something waits for the validation of the season plan'],
                            'hasWorkVersion' => ['type' => 'boolean', 'description' => 'A version is in force and another one is loaded'],
                            'changes' => ['type' => 'array', 'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'family' => ['type' => 'string', 'description' => 'Short name of the changed family (e.g. TeamCoach)'],
                                    'count' => ['type' => 'integer', 'description' => 'Rows added, removed or changed'],
                                    'cold' => ['type' => 'boolean', 'description' => 'A cold change'],
                                ],
                            ]],
                            'review' => ['type' => ['string', 'null'], 'enum' => ['structure', 'settings', null], 'description' => 'What is to review: structure when the club structure changed since the plan was generated; settings when a setting of the validated season plan waits, no work version open; null otherwise'],
                            'canApply' => ['type' => 'boolean', 'description' => 'Something is to review and no work version is open: apply-pending-changes is open'],
                            'canRework' => ['type' => 'boolean', 'description' => 'A version is in force and no work version is open: rework is open'],
                        ],
                    ]),
                    '401' => $unauthorized,
                    '404' => new Response('Unknown plan, or another club\'s (never an existence oracle)'),
                ],
                summary: 'The review banner of a plan: what is to review and which gestures are open',
            )),
            '/api/schedule_plans/{id}/pending-impact' => new PathItem(get: new Operation(
                operationId: 'getApiSchedulePlanPendingImpact',
                tags: ['Schedules'],
                responses: [
                    '200' => $this->schemas->jsonResponse('What keeping the plan without regenerating changes, for any plan: the shape of validate-impact on the version in force (the loaded version when none is in force), plus the coherence check of its touched sessions (broken rules named with their session, missing sessions, inconclusive check). The changed families concern the validated season plan only. Read-only, open to members.', [
                        'type' => 'object',
                        'properties' => [
                            'orphanedFixtures' => ['type' => 'integer', 'description' => 'Home matches that will go back to « à placer »'],
                            'declaredOrphanedFixtures' => ['type' => 'integer', 'description' => 'Subset already declared to the federation'],
                            ...$this->validationImpactProperties(),
                            'incoherences' => ['type' => 'array', 'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'slotId' => ['type' => 'string', 'description' => 'The session of the version in force'],
                                    'teamId' => ['type' => 'string'],
                                    'teamName' => ['type' => 'string'],
                                    'dayOfWeek' => ['type' => 'integer', 'description' => 'ISO weekday, 1 = Monday'],
                                    'startTime' => ['type' => 'string', 'description' => 'HH:MM'],
                                    'rule' => ['type' => 'string', 'description' => 'The broken rule, as the engine names it'],
                                    'label' => ['type' => 'string', 'description' => 'The broken rule, in words'],
                                ],
                            ]],
                            'missingSessions' => ['type' => 'array', 'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'teamId' => ['type' => 'string'],
                                    'teamName' => ['type' => 'string'],
                                    'count' => ['type' => 'integer'],
                                ],
                            ]],
                            'checkInconclusive' => ['type' => 'boolean', 'description' => 'The check could not conclude (too many touched sessions, engine refusal, error or timeout)'],
                            'checkPerformed' => ['type' => 'boolean', 'description' => 'The coherence check ran (managers only, and only when something is to review: it calls the engine); otherwise false and the check lists are empty'],
                        ],
                    ]),
                    '401' => $unauthorized,
                    '404' => new Response('Unknown plan, or another club\'s (never an existence oracle)'),
                ],
                summary: 'What keeping the plan without regenerating changes',
            )),
            '/api/schedule_plans/{id}/apply-pending-changes' => new PathItem(post: new Operation(
                operationId: 'postApiSchedulePlanApplyPendingChanges',
                tags: ['Schedules'],
                responses: [
                    '200' => $this->schemas->jsonResponse('Any plan kept without regenerating: its version in force (the loaded version when none is in force) adopts what waits. The coach of the sessions of the teams whose main coach changed follows; its frozen input and fingerprint are recomputed (only the coach lines of the frozen input when a setting of the plan is not saved, the fingerprint then stays); the validated season plan also adopts its settings copy. The plan is no longer to review. No session moves, no version is born.', [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string', 'description' => 'The version that adopted what waits'],
                        ],
                    ]),
                    '401' => $unauthorized,
                    '403' => new Response('Not a manager of the club'),
                    '404' => new Response('Unknown plan, or another club\'s (never an existence oracle)'),
                    '409' => new Response('The season is read-only, the plan has no version, a work version is open (code=work_version_open), nothing is to review, a generation is running (code=generation_in_progress), or the body lacks the token of what is announced (code=changes_to_confirm, with the announcement of the day)'),
                ],
                summary: 'Keep the plan without regenerating: its version adopts what waits (body: confirmChanges)',
            )),
            '/api/schedule_plans/{id}/retake-season-rules' => new PathItem(post: new Operation(
                operationId: 'postApiSchedulePlanRetakeSeasonRules',
                tags: ['Schedules'],
                responses: [
                    '200' => $this->schemas->jsonResponse('The period plan rules and team links are replaced by those of the season plan in force (its validated version, never pending changes), each with the season rule on/off state. Its dated rules stay; no other plan changes.', [
                        'type' => 'object',
                        'properties' => [
                            'rules' => ['type' => 'integer', 'description' => 'Rules retaken'],
                            'links' => ['type' => 'integer', 'description' => 'Team links retaken'],
                        ],
                    ]),
                    '401' => $unauthorized,
                    '403' => new Response('Not a manager of the club'),
                    '404' => new Response('Unknown plan, or another club\'s (never an existence oracle)'),
                    '409' => new Response('The season is archived, or a generation or a match placement is running for the club (code=generation_in_progress)'),
                    '422' => new Response('The season plan itself: only a period plan retakes the season plan rules'),
                ],
                summary: 'Retake the rules and team links of the season plan in force into a period plan (body: {})',
            )),
            '/api/schedule_plans/{id}/transcribe-from-socle' => new PathItem(post: new Operation(
                operationId: 'postApiSchedulePlanTranscribeFromSocle',
                tags: ['Schedules'],
                responses: [
                    '201' => $this->schemas->jsonResponse('V1 created as a COMPLETED transcription of the season plan pointed version, filtered by the period settings (disabled teams/venues, effective closed weekdays, reduced sessions). Sessions that no longer fit are NOT copied and are returned as the to-replace list (team, weekday, start time, origin venue, reason). No solver call, the plan is NOT pointed.', [
                        'scheduleId' => ['type' => 'string', 'format' => 'uuid'],
                        'toReplace' => ['type' => 'array', 'items' => ['type' => 'object']],
                    ]),
                    '401' => $unauthorized,
                    '404' => $notFound,
                    '409' => new Response('The plan already has versions, is a SEASON plan, or the season plan has no pointed version to transcribe'),
                ],
                summary: 'Birth the period plan V1 as a copy of the season baseline',
            )),
            '/api/schedule_plans/{id}/structure-hash' => new PathItem(get: new Operation(
                operationId: 'getApiSchedulePlanStructureHash',
                tags: ['Schedules'],
                responses: [
                    '200' => $this->schemas->jsonResponse('Fingerprint of the plan CURRENT structure — the very SHA-256 a freshly generated (season) or transcribed (period) version stores as its snapshot hash, computed per plan from the same payload the solver receives (the season payload for a SEASON plan, the period payload with the exact same selection the snapshot rail uses for a period). Equal to the pointed version hash ⇒ the structure has not moved (regenerate stays greyed); different ⇒ it has. Scoped per plan: editing the season grid never moves a period hash, since the period grid is a copy taken at birth. `null` when the structure cannot be built. Read-only, open to members.', [
                        'type' => 'object',
                        'properties' => [
                            'currentStructureHash' => ['type' => ['string', 'null'], 'description' => 'SHA-256 of the current structure payload, or null if it cannot be built'],
                            'unsavedSettings' => ['type' => 'boolean', 'description' => 'True when a plan setting has changed since the loaded version was generated: loading another version would lose it'],
                        ],
                    ]),
                    '401' => $unauthorized,
                    '404' => new Response('Unknown plan, or another club\'s (never an existence oracle)'),
                ],
                summary: 'Current structure fingerprint of a plan, compared against a version snapshot hash',
            )),
            '/api/schedules/{id}/regenerate' => new PathItem(post: new Operation(
                operationId: 'postApiScheduleRegenerate',
                tags: ['Schedules'],
                responses: [
                    '202' => new Response('Regeneration queued (async, progress on the Mercure topic)'),
                    '401' => $unauthorized,
                    '409' => new Response('Version in force, or a generation is already running for this club'),
                    '429' => new Response('Club generation quota reached'),
                ],
                summary: 'Regenerate this version in place',
            )),
            '/api/schedules/{id}/load' => new PathItem(post: new Operation(
                operationId: 'postApiScheduleLoad',
                tags: ['Schedules'],
                responses: [
                    '200' => new Response('The plan settings are back to those of this version, which is now the loaded version of its plan (body: id, status). Does NOT generate.'),
                    '401' => $unauthorized,
                    '404' => $notFound,
                    '409' => new Response('Version not completed, a generation is running (code=generation_in_progress), or the version cannot be loaded (code=load_blocked, error names the reason)'),
                ],
                summary: 'Load a version: put the plan settings back to those of this version (no solve)',
            )),
            '/api/schedules/{id}/fill' => new PathItem(post: new Operation(
                operationId: 'postApiScheduleFill',
                tags: ['Schedules'],
                responses: [
                    '202' => new Response('Fill queued — a new period version that pins the placed sessions and only places the ones to relocate'),
                    '401' => $unauthorized,
                    '409' => new Response('Not a period version, version in force, or a generation is already running'),
                    '422' => new Response('Problem too complex, or a pinned session has no matching slot'),
                    '429' => new Response('Club generation quota reached'),
                ],
                summary: 'Fill the sessions to relocate on a period version (partial solve, placed sessions kept)',
            )),
            '/api/schedules/{id}/socle-deviation' => new PathItem(get: new Operation(
                operationId: 'getApiScheduleSocleDeviation',
                tags: ['Schedules'],
                responses: [
                    '200' => new Response('Named deviations of a CLOSURE period version vs the pointed season plan: `moved` sessions (paired chronologically, season placement → period placement) and `unplaced` sessions (the season remainder, each with a `reason` SERVED from the period selection — team_reduced/venue_disabled/venue_closed, or null when the selection does not explain it), plus the period `window`, `changedSlotIds` (period sessions moved or new), and `teams[]` / `ranks[]` carrying the per-team / per-tier counts (kept, lost, chosen reductions, moved, new); unchanged sessions are counted, never listed; `sharedWith` lists the ids of the teams a session is shared with, and `sharedKept` counts kept sessions shared with another team. Read-only, re-callable.'),
                    '401' => $unauthorized,
                    '403' => new Response('Version belongs to another club'),
                    '404' => $notFound,
                    '409' => new Response('Version not completed, or the season plan has no pointed version to compare against'),
                    '422' => new Response('Not a period plan (SEASON), or the period is not a CLOSURE'),
                ],
                summary: 'Named deviations of a closure period version vs the season plan, computed server-side',
            )),
            '/api/planned-windows' => new PathItem(get: new Operation(
                operationId: 'getApiPlannedWindows',
                tags: ['Cockpit'],
                responses: [
                    '200' => new Response('The period windows another plan ALREADY governs inside `[start, end]`, sorted by start date — served so the UI never offers a week whose plan creation the server would refuse with 409. Same predicate as the write guard, by construction. Each `windows[]` item: `entryId`, `title`, `startDate`, `endDate`, `label`, and `reason` — the ready-to-display sentence, composed server-side by the same helper that names the 409 refusal, and shown as-is (the UI adds only the shortcut to the conflicting planning; it never composes a domain sentence). With `entryId` the querying family is excluded (mother and sibling weeks are legitimate); with `seasonId` (mother not yet created) nothing is excluded. Read-only, open to members.'),
                    '400' => new Response('No club in context'),
                    '401' => $unauthorized,
                    '404' => new Response('Unknown entryId/seasonId, or belonging to another club (never an existence oracle)'),
                    '422' => new Response('Missing or malformed start/end (YYYY-MM-DD), or neither entryId nor seasonId given'),
                ],
                summary: 'Period windows already planned inside a date range, served for the UI',
                parameters: [
                    ['name' => 'start', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'date'], 'description' => 'Window lower bound (YYYY-MM-DD)'],
                    ['name' => 'end', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'date'], 'description' => 'Window upper bound (YYYY-MM-DD)'],
                    ['name' => 'entryId', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'The materialised period entry; its season is used and its root family excluded. Provide this OR seasonId'],
                    ['name' => 'seasonId', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'The season, for the "mother not yet created" path (no family excluded). Provide this OR entryId'],
                ],
            )),
            '/api/reservations/group' => new PathItem(post: new Operation(
                operationId: 'postApiReservationsGroup',
                tags: ['Reservation'],
                responses: [
                    '201' => $this->schemas->jsonResponse('Shared-training block or group reserved on one slot: N reservations (one per member) written in a single flush; the response carries their ids', [
                        'type' => 'object',
                        'properties' => [
                            'ids' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uuid']],
                            'count' => ['type' => 'integer'],
                        ],
                    ]),
                    '400' => new Response('Invalid JSON, or a missing/malformed field (no sharedTrainingBlockId given)'),
                    '401' => $unauthorized,
                    '403' => new Response('Not a management member'),
                    '404' => new Response('Unknown mutualisation block (or another club\'s — never an existence oracle)'),
                    '409' => new Response('Archived season (read-only)'),
                    '422' => new Response('Scope mismatch (block not declared for this plan), closed venue, occupied slot (exclusivity), shared-sessions ceiling reached, a member over its weekly sessions, or unknown schedule plan'),
                ],
                summary: 'Reserve a mutualisation block on one slot (atomic batch write of one HARD reservation per member)',
                requestBody: $this->schemas->jsonBody([
                    'type' => 'object',
                    'required' => ['sharedTrainingBlockId', 'venueId', 'dayOfWeek', 'startTime'],
                    'properties' => [
                        'sharedTrainingBlockId' => ['type' => 'string', 'format' => 'uuid', 'description' => 'The mutualisation block (a set of teams that behaves as one team)'],
                        'venueId' => ['type' => 'string', 'format' => 'uuid'],
                        'dayOfWeek' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 7],
                        'startTime' => ['type' => 'string', 'description' => 'HH:MM'],
                        'durationMinutes' => ['type' => 'integer', 'default' => 90],
                        'schedulePlanId' => ['type' => 'string', 'format' => 'uuid', 'nullable' => true, 'description' => 'NULL = base (season) plan; set = a period overlay — must match the block\'s own scope'],
                    ],
                ]),
            )),
            '/api/teams/reorder' => new PathItem(post: new Operation(
                operationId: 'postApiTeamsReorder',
                tags: ['Teams'],
                responses: [
                    '200' => new Response('New tier order persisted for every team, in ONE transaction'),
                    '401' => $unauthorized,
                    '422' => new Response('Unknown team, or a team outside the current club'),
                ],
                summary: 'Bulk reorder — atomic, so concurrent PUTs never race on the optimistic-lock version',
            )),
            '/api/constraints/validate' => new PathItem(post: new Operation(
                operationId: 'postApiConstraintsValidate',
                tags: ['Constraints'],
                responses: [
                    '200' => new Response('Advisory pre-solve report: blocking errors and warnings'),
                    '401' => $unauthorized,
                ],
                summary: 'Advisory gate — never writes, and does NOT run on generate/regenerate',
            )),
            '/api/venue_training_slots/{id}/deletion-impact' => new PathItem(get: new Operation(
                operationId: 'getApiVenueTrainingSlotDeletionImpact',
                tags: ['Deletion'],
                responses: [
                    '200' => new Response('What deleting this availability slot would destroy — announced BEFORE confirmation. Its children never cite the slot id: reservations and the HARD locks they materialised attach by (venue, weekday, start time) AND by LAYER, so the counts are bounded to the slot own layer (season grid vs a period copy). Solver-chosen SOFT/NONE placements are results, never touched. `lockedSessions` = the locked sessions the slot carries, `{teamName, dayOfWeek, startTime: "HH:MM"}`, once each whatever the number of versions of its plan carrying them (they leave every version, the one in force included), sorted. `strong` = that list is not empty: `DELETE /api/venue_training_slots/{id}?confirm=<confirmToken>` is then required, otherwise 409 `impact_to_confirm` with the up-to-date announcement and nothing written. `confirmToken` = signed fingerprint of the lines and of the reservations and locked sessions themselves. Read-only.'),
                    '401' => $unauthorized,
                    '403' => new Response('Slot belongs to another club'),
                    '404' => $notFound,
                ],
                summary: 'Impact of deleting this availability slot, computed server-side',
            )),
            '/api/plan_venues/{id}/grid-impact' => new PathItem(get: new Operation(
                operationId: 'getApiPlanVenueGridImpact',
                tags: ['Deletion'],
                responses: [
                    '200' => new Response('What emptying or resetting the grid of this venue in this period takes away — announced BEFORE confirmation: `lockedSessions`, the locked sessions of the venue in every version of the plan, `{teamName, dayOfWeek, startTime: "HH:MM"}`, once each, sorted. Read outside the season scope (a period of the next season is read without a season header). Read-only.'),
                    '401' => $unauthorized,
                    '404' => new Response('Unknown line, or a line of another club (same status, same body)'),
                    '422' => new Response('The line belongs to the season plan: the grid is set on a period'),
                ],
                summary: 'Locked sessions taken away by emptying or resetting a period venue grid',
            )),
            '/api/venues/{id}/deletion-impact' => new PathItem(get: new Operation(
                operationId: 'getApiVenueDeletionImpact',
                tags: ['Deletion'],
                responses: [
                    '200' => new Response('What deleting this entity would destroy — announced BEFORE confirmation. `lines` are counted by walking the SAME cascade plan the delete executes (App\\Deletion\\CascadePlan), labels included, so a destruction can never be added without its announcement. `blocked` is always false and `reason` null: no deletion is refused outright. `strong` = the deletion takes something with it (a line, a touched plan or a match): `DELETE …?confirm=<confirmToken>` is then required, otherwise 409 `impact_to_confirm` with the up-to-date announcement (`impact`) and nothing written. `confirmToken` = signed fingerprint of this announcement for this entity, served even when not strong; it changes as soon as the announcement does. `plans` = every plan the deletion touches (a line of the entity other than an unchecked participation), finished period plans included, season plan first then by start date, each with its sessions of the entity in its validated (else loaded, else latest finished) version, its other lines (`settings`) and `finished`; after the deletion the unfinished ones read "the club structure changed: this plan needs a review". `placedFixtures` = every match designating this venue, whatever its stage (an imported unplaced one included), all reverting to "to be placed" when it is removed (same count as the `venue_fixture` line); `declaredFixtures` is the subset already entered or validated with the federation, to re-submit; `playedFixtures` the subset whose date is past for the club. Read-only.'),
                    '401' => $unauthorized,
                    '403' => new Response('Entity belongs to another club'),
                    '404' => $notFound,
                ],
                summary: 'Impact of deleting this venue, computed server-side',
            )),
            '/api/teams/{id}/deletion-impact' => new PathItem(get: new Operation(
                operationId: 'getApiTeamDeletionImpact',
                tags: ['Deletion'],
                responses: [
                    '200' => new Response('What deleting this entity would destroy — announced BEFORE confirmation. `lines` are counted by walking the SAME cascade plan the delete executes (App\\Deletion\\CascadePlan), labels included, so a destruction can never be added without its announcement. `blocked` is always false and `reason` null: no deletion is refused outright. `strong` = the deletion takes something with it (a line, a touched plan or a match): `DELETE …?confirm=<confirmToken>` is then required, otherwise 409 `impact_to_confirm` with the up-to-date announcement (`impact`) and nothing written. `confirmToken` = signed fingerprint of this announcement for this entity, served even when not strong; it changes as soon as the announcement does. `plans` = every plan the deletion touches (a line of the entity other than an unchecked participation), finished period plans included, season plan first then by start date, each with its sessions of the entity in its validated (else loaded, else latest finished) version, its other lines (`settings`) and `finished`; after the deletion the unfinished ones read "the club structure changed: this plan needs a review". `placedFixtures`, `declaredFixtures` and `playedFixtures` are zero (venue only). Read-only.'),
                    '401' => $unauthorized,
                    '403' => new Response('Entity belongs to another club'),
                    '404' => $notFound,
                ],
                summary: 'Impact of deleting this team, computed server-side',
            )),
            '/api/plan_teams/{id}/uncheck-impact' => new PathItem(get: new Operation(
                operationId: 'getApiPlanTeamUncheckImpact',
                tags: ['PlanTeam'],
                responses: [
                    '200' => new Response('What unchecking this team from this plan does, in this plan only — announced BEFORE confirmation. `lines` = `{key, count, one, many, effect}`, zero counts left out: `effect: removed` (its reserved slots, its own share of a group reservation — the other members keep theirs —, its locked sessions of the loaded version) or `dormant` (its rules, links and groups: kept, not sent to the solver, back as they were once re-checked; a group that keeps at least two other checked members goes on without it, `plan_team_group_left`). `confirmToken` = signed fingerprint of this announcement, always served: as soon as a line is `removed`, `PUT /api/plan_teams/{id}?confirm=<confirmToken>` with `participates: false` is required, otherwise 409 `impact_to_confirm` with the up-to-date announcement (`impact`) and nothing written. Read-only.'),
                    '401' => $unauthorized,
                    '404' => $notFound,
                ],
                summary: 'Impact of unchecking this team from this plan, computed server-side',
            )),
            '/api/coaches/{id}/deletion-impact' => new PathItem(get: new Operation(
                operationId: 'getApiCoachDeletionImpact',
                tags: ['Deletion'],
                responses: [
                    '200' => new Response('What deleting this entity would destroy — announced BEFORE confirmation. `lines` are counted by walking the SAME cascade plan the delete executes (App\\Deletion\\CascadePlan), labels included, so a destruction can never be added without its announcement. `blocked` is always false and `reason` null: no deletion is refused outright. `strong` = the deletion takes something with it (a line, a touched plan or a match): `DELETE …?confirm=<confirmToken>` is then required, otherwise 409 `impact_to_confirm` with the up-to-date announcement (`impact`) and nothing written. `confirmToken` = signed fingerprint of this announcement for this entity, served even when not strong; it changes as soon as the announcement does. `plans` = every plan the deletion touches (a line of the entity other than an unchecked participation), finished period plans included, season plan first then by start date, each with its sessions of the entity in its validated (else loaded, else latest finished) version, its other lines (`settings`) and `finished`; after the deletion the unfinished ones read "the club structure changed: this plan needs a review". `placedFixtures`, `declaredFixtures` and `playedFixtures` are zero (venue only). Read-only.'),
                    '401' => $unauthorized,
                    '403' => new Response('Entity belongs to another club'),
                    '404' => $notFound,
                ],
                summary: 'Impact of deleting this coach, computed server-side',
            )),
            '/api/calendar_entries/{id}/deletion-impact' => new PathItem(get: new Operation(
                operationId: 'getApiCalendarEntryDeletionImpact',
                tags: ['Deletion'],
                responses: [
                    '200' => new Response('What deleting this period would destroy — announced BEFORE confirmation. One line at most, `validated_period_plan`: the validated plannings the deletion erases (the period own plan and those of its weeks), absent when there is none. `strong` = at least one validated planning goes: `DELETE /api/calendar_entries/{id}?confirm=<confirmToken>` is then required, otherwise 409 `impact_to_confirm` with the up-to-date announcement (`impact`) and nothing written. `blocked` false, `reason` null, `plans` empty, fixture counts zero. Read-only.'),
                    '401' => $unauthorized,
                    '404' => $notFound,
                ],
                summary: 'Impact of deleting this period, computed server-side',
            )),
            '/api/calendar-entries/{id}/conflicts' => new PathItem(get: new Operation(
                operationId: 'getApiCalendarEntryConflicts',
                tags: ['Cockpit'],
                responses: [
                    '200' => new Response('Venue closures declared over this period (venue, title, dates, closed weekdays) plus the baseline sessions that fall on a closed venue during the window; sessions require a chosen season plan, closures do not'),
                    '401' => $unauthorized,
                    '404' => $notFound,
                ],
                summary: 'Venue closures and clashing baseline sessions for a period',
            )),
            '/api/reset-season' => new PathItem(post: new Operation(
                operationId: 'postApiResetSeason',
                tags: ['Season'],
                responses: [
                    '200' => new Response('Season workspace emptied'),
                    '401' => $unauthorized,
                    '403' => new Response('Member but not a management role'),
                    '409' => new Response('A generation is running, or the season is archived'),
                ],
                summary: 'Destructive — empties the season workspace (management only)',
            )),
            '/api/club/appearance' => new PathItem(patch: new Operation(
                operationId: 'patchApiClubAppearance',
                tags: ['Club'],
                responses: [
                    '200' => new Response('Appearance updated'),
                    '400' => new Response('No club in context, or invalid JSON'),
                    '404' => new Response('Club not found'),
                ],
                summary: 'Club colours and display preferences',
            )),
            '/api/club/short-name' => new PathItem(patch: new Operation(
                operationId: 'patchApiClubShortName',
                tags: ['Club'],
                responses: [
                    '200' => new Response('Short name set (returns { shortName }); empty/null clears it (falls back to the long name)'),
                    '400' => new Response('No club in context, or invalid JSON'),
                    '403' => new Response('Not a management member'),
                    '404' => new Response('Club not found'),
                    '422' => new Response('Short name must be 1-20 chars: letters, digits, spaces and & . - \' only'),
                ],
                summary: 'Set the club short name — the email display label (management only; empty clears it)',
            )),
            '/api/club/siege' => new PathItem(patch: new Operation(
                operationId: 'patchApiClubSiege',
                tags: ['Club'],
                responses: [
                    '200' => new Response('Siège set — the server re-geocoded the address and wrote the club address/postcode/city + coordinates from its BAN hit (returns { address, postalCode, city, geolocated }); a forged latitude in the body is ignored'),
                    '400' => new Response('No club in context, or invalid JSON'),
                    '403' => new Response('Not a management member'),
                    '404' => new Response('Club not found'),
                    '422' => new Response('Address not found — refine the street and city'),
                    '502' => new Response('Geocoding service unreachable — retry later'),
                ],
                summary: 'Set the club siège from a free-text address (management only; the server re-geocodes, never the client)',
            )),
            '/api/club/logo' => new PathItem(
                post: new Operation(
                    operationId: 'postApiClubLogo',
                    tags: ['Club'],
                    responses: [
                        '200' => new Response('Logo stored; returns its URL'),
                        '400' => new Response('No club in context, or no file in the "file" field'),
                        '404' => new Response('Club not found'),
                        '422' => new Response('Larger than 500 KB, or not PNG/JPEG/WebP'),
                    ],
                    summary: 'Upload the club logo (multipart, MIME and size validated server-side)',
                ),
                delete: new Operation(
                    operationId: 'deleteApiClubLogo',
                    tags: ['Club'],
                    responses: [
                        '200' => new Response('Logo removed'),
                        '400' => new Response('No club in context'),
                        '404' => new Response('Club not found'),
                    ],
                    summary: 'Remove the club logo',
                ),
            ),
            '/api/clubs/{clubId}/logo' => new PathItem(get: new Operation(
                operationId: 'getApiClubLogo',
                tags: ['Club'],
                responses: [
                    '200' => new Response('Logo bytes (PUBLIC_ACCESS — read-only, no tenant)'),
                    '404' => new Response('No logo for this club'),
                ],
                summary: 'Serve a club logo',
            )),
            '/api/club/ffbb-import' => new PathItem(post: new Operation(
                operationId: 'postApiClubFfbbImport',
                tags: ['Club'],
                responses: [
                    '200' => new Response('Club refreshed from the FFBB public API (best-effort)'),
                    '401' => $unauthorized,
                    '403' => new Response('Member but not a management role'),
                ],
                summary: 'Re-import the club identity from FFBB (hosts hard-coded, SSRF-safe)',
            )),
            '/api/memberships' => new PathItem(get: new Operation(
                operationId: 'getApiMembershipsList',
                tags: ['Memberships'],
                responses: [
                    '200' => new Response('Active members of the current club (id, userId, email, firstName, lastName, role, isSelf); with `?includeDeactivated=1`, also a `deactivated` array of the same shape'),
                    '401' => $unauthorized,
                    '403' => new Response('Member but not a management role'),
                ],
                summary: 'List the active members of the current club (management-only)',
                parameters: [
                    ['name' => 'includeDeactivated', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'boolean'], 'description' => 'When truthy (1/true), also return a `deactivated` array of deactivated (reactivable) memberships alongside `members`'],
                ],
            )),
            '/api/memberships/pending' => new PathItem(get: new Operation(
                operationId: 'getApiMembershipsPending',
                tags: ['Memberships'],
                responses: [
                    '200' => new Response('Pending membership requests for the current club (deactivated members excluded)'),
                    '401' => $unauthorized,
                    '403' => new Response('Member but not a management role'),
                ],
                summary: 'Membership requests awaiting a decision',
            )),
            '/api/memberships/{id}/approve' => new PathItem(post: new Operation(
                operationId: 'postApiMembershipApprove',
                tags: ['Memberships'],
                responses: [
                    '200' => new Response('Membership activated with the required role (body {"role":"admin"|"member"})'),
                    '401' => $unauthorized,
                    '403' => new Response('Member but not a management role'),
                    '404' => $notFound,
                    '409' => new Response('Target is not genuinely pending (already active, or deactivated — use reactivate)'),
                    '422' => new Response('Role missing, or outside the assignable set (admin|member)'),
                ],
                summary: 'Approve a membership request, setting its role (required body {"role":"admin"|"member"})',
            )),
            '/api/memberships/{id}/role' => new PathItem(post: new Operation(
                operationId: 'postApiMembershipRole',
                tags: ['Memberships'],
                responses: [
                    '200' => new Response('Role changed'),
                    '401' => $unauthorized,
                    '403' => new Response('Member but not a management role'),
                    '404' => $notFound,
                    '409' => new Response('Would leave the club without an active manager'),
                    '422' => new Response('Role missing, or outside the assignable set (admin|member)'),
                ],
                summary: 'Change a member role (required body {"role":"admin"|"member"}, management-only)',
            )),
            '/api/memberships/{id}/deactivate' => new PathItem(post: new Operation(
                operationId: 'postApiMembershipDeactivate',
                tags: ['Memberships'],
                responses: [
                    '200' => new Response('Membership deactivated'),
                    '401' => $unauthorized,
                    '403' => new Response('Member but not a management role'),
                    '404' => $notFound,
                    '409' => new Response('Not an active membership, or would leave the club without an active manager'),
                ],
                summary: 'Deactivate an active membership (management-only)',
            )),
            '/api/memberships/{id}/reactivate' => new PathItem(post: new Operation(
                operationId: 'postApiMembershipReactivate',
                tags: ['Memberships'],
                responses: [
                    '200' => new Response('Membership reactivated with its prior role'),
                    '401' => $unauthorized,
                    '403' => new Response('Member but not a management role'),
                    '404' => $notFound,
                    '409' => new Response('Not a deactivated membership (a pending one activates only via approve)'),
                ],
                summary: 'Reactivate a deactivated membership (management-only)',
            )),
            '/api/memberships/me/manager-request' => new PathItem(
                post: new Operation(
                    operationId: 'postApiMembershipManagerRequest',
                    tags: ['Memberships'],
                    responses: [
                        '201' => new Response('Request sent: `{"status":"pending","since"}` (club with managers — they decide) or `{"status":"club_pending","since","clubEmailKnown"}` (club without a manager — the club official address decides)'),
                        '401' => $unauthorized,
                        '403' => new Response('No active membership in the current club'),
                        '409' => new Response('Already a manager, a request is already pending, demo club / club without FFBB code, or a recent refusal by the club official address'),
                        '429' => new Response('Daily per-user or per-club request limit reached'),
                    ],
                    summary: 'An active Member asks to become a manager of the current club',
                ),
                delete: new Operation(
                    operationId: 'deleteApiMembershipManagerRequest',
                    tags: ['Memberships'],
                    responses: [
                        '204' => new Response('Request cancelled (any link sent to the club official address is dead)'),
                        '401' => $unauthorized,
                        '403' => new Response('No active membership in the current club'),
                        '404' => new Response('No request to cancel'),
                    ],
                    summary: 'The Member cancels their request to become a manager',
                ),
            ),
            '/api/memberships/{id}/manager-request/refuse' => new PathItem(post: new Operation(
                operationId: 'postApiMembershipManagerRequestRefuse',
                tags: ['Memberships'],
                responses: [
                    '200' => new Response('Request refused: `{id, role, isActive, isSelf}` — the Member keeps read-only access and may ask again'),
                    '401' => $unauthorized,
                    '403' => new Response('Member but not a management role'),
                    '404' => $notFound,
                    '409' => new Response('No pending request'),
                ],
                summary: 'Refuse a Member request to become a manager (accepting = the role change, body {"role":"admin"})',
            )),
            '/api/memberships/{id}/reject' => new PathItem(post: new Operation(
                operationId: 'postApiMembershipReject',
                tags: ['Memberships'],
                responses: [
                    '204' => new Response('Membership request rejected'),
                    '401' => $unauthorized,
                    '403' => new Response('Member but not a management role'),
                    '404' => $notFound,
                    '409' => new Response('Target is not genuinely pending (an active member is deactivated, never rejected)'),
                ],
                summary: 'Reject a membership request',
            )),
            '/api/password/forgot' => new PathItem(post: new Operation(
                operationId: 'postApiPasswordForgot',
                tags: ['Auth'],
                responses: [
                    '200' => new Response('Always 200 — the response never reveals whether the email exists (anti-enumeration)'),
                    '429' => new Response('Per-IP rate limit'),
                ],
                summary: 'Request a password reset link (PUBLIC_ACCESS)',
            )),
            '/api/password/reset' => new PathItem(post: new Operation(
                operationId: 'postApiPasswordReset',
                tags: ['Auth'],
                responses: [
                    '200' => new Response('Password changed'),
                    '400' => new Response('Token unknown, expired or already used, or password too short'),
                ],
                summary: 'Consume a password reset token (PUBLIC_ACCESS)',
            )),
        ];
    }
}
