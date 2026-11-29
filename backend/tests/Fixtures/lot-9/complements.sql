-- Compléments du décor des références 23 et 24 (lot 9, PR 1), écrits à la main dans le schéma d'avant le lot 4
-- (tests/Fixtures/lot-4/schema-avant.sql). Chaque section se joue APRÈS la section de base qu'elle nomme dans
-- tests/Fixtures/lot-4/decor-avant.sql : « -- @reference <nom> @base <section> ».
-- Mêmes lignes, mêmes identifiants que EngineRequestRulesNetDecorTrait : un identifiant changé là se change ici.
-- Les plans et les lieux de la section de base portent des identifiants tirés au hasard : on les relit.
--
-- Seconde forme (lot 9, PR 6) : « -- @complete <section> » ajoute ses lignes à une section existante de
-- decor-avant.sql, sans créer de référence. Les sections 7 et 8 y reçoivent l'habitude de match de SM1 (samedi,
-- 20:00, sans gymnase) : le plan exige 0 équipe avec un jour de match sans habitude (mesure 1, §6), et la migration
-- de la PR 6 s'annule sinon ; le décor est mis à ce niveau. La demande 7 et 8 reste identique : `matchDay` 6, tiré
-- de l'habitude. Le cas faussé (jour de match sans habitude) : Lot4MigrationChainTest.

-- @reference periode-24-vacances-regle-eteinte-cochee @base periode-12-vacances-reglages
INSERT INTO public.venue_travel_rule_setting (id, version, created_at, updated_at, club_id, season_id, intensity, tolerance_minutes, default_minutes) VALUES ('7a7e5e70-0000-4000-8000-000000000023', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', '5ea50000-0000-4000-8000-000000000001', 'MANDATORY', 10, 15);
INSERT INTO public.place_travel_time (id, version, created_at, updated_at, club_id, place_a_id, place_b_id, driving_minutes, walking_minutes, driving_source, walking_source) SELECT '7a7e0000-0000-4000-8000-000000000023', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', LEAST(n.place_id, s.place_id), GREATEST(n.place_id, s.place_id), 14, 35, 'MANUAL', 'MANUAL' FROM public.venue n, public.venue s WHERE n.id = 'be0e0000-0000-4000-8000-000000000001' AND s.id = 'be0e0000-0000-4000-8000-000000000002';
INSERT INTO public.team_link (id, version, created_at, updated_at, club_id, season_id, team_a_id, team_b_id, link_type, training_intensity) VALUES ('11c00000-0000-4000-8000-000000000023', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', '5ea50000-0000-4000-8000-000000000001', '7ea00000-0000-4000-8000-000000000002', '7ea00000-0000-4000-8000-000000000003', 'BACK_TO_BACK', 'MANDATORY');
INSERT INTO public."constraint" (id, version, created_at, updated_at, club_id, season_id, name, scope, scope_target_id, family, rule_type, config, is_active, sort_order, calendar_entry_id) VALUES ('c0570000-0000-4000-8000-000000000023', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', '5ea50000-0000-4000-8000-000000000001', 'Contrainte 23', 'TEAM', '7ea00000-0000-4000-8000-000000000003', 'TIME', 'HARD', '{"minStartTime":"20:30"}', false, 0, NULL);
INSERT INTO public.constraint_period_override (id, version, created_at, updated_at, club_id, season_id, constraint_id, is_active, schedule_plan_id) SELECT 'dc000000-0000-4000-8000-000000000023', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', '5ea50000-0000-4000-8000-000000000001', 'c0570000-0000-4000-8000-000000000023', true, p.id FROM public.schedule_plan p WHERE p.season_id = '5ea50000-0000-4000-8000-000000000001' AND p.type = 'HOLIDAY';

-- @reference socle-23-trajet-passerelle-regle-eteinte @base socle-1-premiere-generation-brouillon
INSERT INTO public.venue_travel_rule_setting (id, version, created_at, updated_at, club_id, season_id, intensity, tolerance_minutes, default_minutes) VALUES ('7a7e5e70-0000-4000-8000-000000000023', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', '5ea50000-0000-4000-8000-000000000001', 'MANDATORY', 10, 15);
INSERT INTO public.place_travel_time (id, version, created_at, updated_at, club_id, place_a_id, place_b_id, driving_minutes, walking_minutes, driving_source, walking_source) SELECT '7a7e0000-0000-4000-8000-000000000023', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', LEAST(n.place_id, s.place_id), GREATEST(n.place_id, s.place_id), 14, 35, 'MANUAL', 'MANUAL' FROM public.venue n, public.venue s WHERE n.id = 'be0e0000-0000-4000-8000-000000000001' AND s.id = 'be0e0000-0000-4000-8000-000000000002';
INSERT INTO public.team_link (id, version, created_at, updated_at, club_id, season_id, team_a_id, team_b_id, link_type, training_intensity) VALUES ('11c00000-0000-4000-8000-000000000023', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', '5ea50000-0000-4000-8000-000000000001', '7ea00000-0000-4000-8000-000000000002', '7ea00000-0000-4000-8000-000000000003', 'BACK_TO_BACK', 'MANDATORY');
INSERT INTO public."constraint" (id, version, created_at, updated_at, club_id, season_id, name, scope, scope_target_id, family, rule_type, config, is_active, sort_order, calendar_entry_id) VALUES ('c0570000-0000-4000-8000-000000000023', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', '5ea50000-0000-4000-8000-000000000001', 'Contrainte 23', 'TEAM', '7ea00000-0000-4000-8000-000000000003', 'TIME', 'HARD', '{"minStartTime":"20:30"}', false, 0, NULL);

-- @complete socle-7-regles-de-groupe-et-jour-de-match
INSERT INTO public.team_match_habit (id, version, created_at, updated_at, club_id, season_id, team_id, day_of_week, kickoff_time, venue_id, week) VALUES ('ab170000-0000-4000-8000-000000000607', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', '5ea50000-0000-4000-8000-000000000001', '7ea00000-0000-4000-8000-000000000003', 6, '20:00:00', NULL, 'A');

-- @complete periode-8-regle-de-groupe
INSERT INTO public.team_match_habit (id, version, created_at, updated_at, club_id, season_id, team_id, day_of_week, kickoff_time, venue_id, week) VALUES ('ab170000-0000-4000-8000-000000000608', 1, now(), now(), 'c10b0000-0000-4000-8000-000000000001', '5ea50000-0000-4000-8000-000000000001', '7ea00000-0000-4000-8000-000000000003', 6, '20:00:00', NULL, 'A');
