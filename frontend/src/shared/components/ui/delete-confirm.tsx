import type { DeletionImpact, DeletionImpactPlan } from "@/shared/api/deletionImpact";
import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";
import { DELETE_CONFIRM_TEXTS } from "@/shared/components/ui/delete-confirm-texts";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";

/**
 * « 2 séances », « 1 séance sans coach », « aucune séance », puis « , 1 réglage », puis « (terminé) ». Pour un coach, ses
 * règles sont nommées à part : en tête quand le planning n'a aucune de ses séances, c'est la cause (« 1 règle sur ce
 * coach, aucune séance »), après les séances sinon (« 2 séances sans coach, 1 règle sur ce coach »).
 */
function touchedPlanDetail(plan: DeletionImpactPlan, sessionsLoseCoach: boolean): string {
  const coachless = sessionsLoseCoach ? " sans coach" : "";
  const sessions = 0 === plan.sessions ? "aucune séance" : `${plan.sessions} ${plan.sessions > 1 ? "séances" : "séance"}${coachless}`;
  const rules = sessionsLoseCoach ? plan.rules : 0;
  const rulesText = `${rules} ${rules > 1 ? "règles" : "règle"} sur ce coach`;
  const head = 0 === rules ? sessions : 0 === plan.sessions ? `${rulesText}, ${sessions}` : `${sessions}, ${rulesText}`;
  const others = plan.settings - rules;
  const settings = 0 === others ? "" : `, ${others} ${others > 1 ? "réglages" : "réglage"}`;
  // Espace insécable : « (terminé) » ne part jamais seul à la ligne.
  return `${head}${settings}${plan.finished ? " (terminé)" : ""}`;
}

interface DeleteConfirmProps {
  open: boolean;
  /** The thing being deleted, shown in the title + sentence (e.g. a team/coach/venue name). */
  entityName: string;
  /**
   * P3-16 — l'impact CALCULÉ PAR LE SERVEUR (`GET /api/{venues|teams|coaches}/{id}/deletion-impact`).
   * `undefined` = pas encore répondu, `null` = pas d'impact serveur pour ce type d'objet.
   */
  impact?: DeletionImpact | null;
  /** L'impact serveur est en vol : on ne laisse pas confirmer à l'aveugle. */
  impactLoading?: boolean;
  /** L'impact serveur n'a pas pu être lu : on le DIT, on ne prétend pas qu'il n'y a rien. */
  impactFailed?: boolean;
  /**
   * The entity also owns reservations that can live in period plans (overlays):
   * the base-scope impact counts under-report those, so the permanence caution
   * names them explicitly. Set for team / venue / slot (not coach).
   */
  affectsPeriodPlans?: boolean;
  /** Un coach supprimé : ses séances restent, sans coach (« 2 séances sans coach » par planning touché). */
  sessionsLoseCoach?: boolean;
  /** Une conséquence que seul l'appelant connaît, dite en clair avant le geste. */
  note?: string;
  confirmLabel?: string;
  /** Reçoit le jeton de l'annonce affichée (`impact.confirmToken`), que le serveur exige pour une suppression forte. */
  onConfirm: (confirmToken?: string) => void;
  onCancel: () => void;
}

/**
 * Destructive-delete confirmation that spells out the IMPACT: the manager sees exactly what
 * interlinked data the cascade will remove — before it happens.
 *
 * ⚑ **P3-16 : les comptes viennent du SERVEUR.** Ils étaient auparavant calculés par chaque
 * appelant depuis son cache react-query, et la modale annonçait 2 ou 3 familles quand la
 * cascade en emportait dix : l'écran ne pouvait pas dire vrai, il n'avait chargé ni les
 * matchs, ni les contraintes, ni les séances des autres plannings. Les libellés eux-mêmes
 * viennent du serveur, pour qu'une famille ajoutée à la cascade s'affiche d'office au lieu de
 * disparaître en silence faute de traduction ici.
 *
 * Trois précisions que le serveur ajoute et qui décident du geste : le geste est-il REFUSÉ
 * (périmètre engagé), quels **plannings** sont touchés (chacun avec ses séances et ses réglages,
 * période terminée comprise), et combien de matchs **déjà déclarés à la fédération** perdront
 * leur salle (DOC-2).
 *
 * Tant que l'impact n'a pas répondu, la confirmation reste DÉSACTIVÉE — confirmer à l'aveugle
 * est exactement le défaut corrigé ici.
 */
export function DeleteConfirm({
  open,
  entityName,
  impact,
  impactLoading = false,
  impactFailed = false,
  affectsPeriodPlans = false,
  sessionsLoseCoach = false,
  note,
  confirmLabel = "Supprimer",
  onConfirm,
  onCancel,
}: DeleteConfirmProps) {
  // P4-108 — plus AUCUN compte local : les quatre gestes de suppression (salle, équipe,
  // coach, créneau) lisent l'impact du serveur. La prop `impacts` a disparu avec son dernier
  // appelant, pour qu'on ne puisse plus recompter ici par commodité.
  const blocked = true === impact?.blocked;
  // P4-270 — matchs déjà placés dans ce gymnase qui redeviendront « à placer » ; `declared` en
  // est le sous-ensemble déjà déposé à la fédération (à re-soumettre). Zéro hors gymnase.
  const placedFixtures = impact?.placedFixtures ?? 0;
  const declaredFixtures = impact?.declaredFixtures ?? 0;
  const playedFixtures = impact?.playedFixtures ?? 0;
  // Lot 6, PR 2 — une suppression qui emporte quelque chose (le serveur le dit) ne se confirme qu'après avoir écrit le mot.
  const strong = true === impact?.strong;
  // P4-270 — la phrase placedFixtures ci-dessous couvre EXACTEMENT le même ensemble que la ligne
  // de cascade `venue_fixture` (les matchs qui perdent leur salle) : on retire cette puce quand la
  // phrase est rendue, pour ne pas dire deux fois la même chose. Filtre par CLÉ (jamais le libellé,
  // porté par le serveur). placedFixtures = 0 → la puce n'existe de toute façon pas.
  const lines = (impact?.lines ?? []).filter((line) => !(placedFixtures > 0 && "venue_fixture" === line.key));
  // Lot 6, PR 2 — un créneau qui porte des séances verrouillées les NOMME (servies par le serveur) : leur ligne remplace
  // la ligne comptée `slot_hard_lock`, et la fenêtre dit qu'elles quittent toutes les versions du planning.
  const lockedSessions = impact?.lockedSessions ?? [];
  const plans = impact?.plans ?? [];
  const impactLines = (
    <>
      La suppression de « {entityName} » retirera aussi&nbsp;:
      <ul className="mt-2 list-disc space-y-0.5 pl-5">
        {lines.map((line) =>
          lockedSessions.length > 0 && "slot_hard_lock" === line.key ? (
            <li key={line.key}>{DELETE_CONFIRM_TEXTS.lockedSessionsLine(lockedSessions)}</li>
          ) : (
            <li key={line.one}>
              {line.count} {line.count > 1 ? line.many : line.one}
            </li>
          ),
        )}
      </ul>
      {lockedSessions.length > 0 ? <p className="mt-2">{DELETE_CONFIRM_TEXTS.lockedSessionsLeaveEveryVersion(lockedSessions.length)}</p> : null}
    </>
  );
  const description = (
    <>
      {undefined !== note ? <p className="mb-3 text-foreground">{note}</p> : null}
      {blocked ? (
        <p className="font-medium text-foreground">{impact?.reason}</p>
      ) : (
        <>
          {impactLoading ? <p className="text-muted-foreground">Calcul de ce qui sera supprimé…</p> : null}
          {impactFailed ? (
            // Ne JAMAIS présenter un impact inconnu comme un impact vide.
            <p className="font-medium text-foreground">Impossible de vérifier ce que cette suppression emportera. Réessayez plus tard.</p>
          ) : null}
          {/* Une annonce forte (le serveur le dit) se lit comme destructive ; une annonce faible reste neutre. */}
          {lines.length > 0 ? strong ? <NoticeBanner tone="destructive">{impactLines}</NoticeBanner> : impactLines : null}
          {/* Bulle, PR 2 — chaque planning touché, servi par le serveur, période terminée comprise ; après la
              suppression, ceux qui ne sont pas terminés se diront « à revoir ». */}
          {plans.length > 0 ? (
            <div className="mt-3 text-foreground">
              <p>Plannings touchés&nbsp;:</p>
              <ul className="mt-1 list-disc space-y-0.5 pl-5">
                {plans.map((plan) => (
                  <li key={plan.planId}>
                    <strong>{plan.name}</strong>&nbsp;: {touchedPlanDetail(plan, sessionsLoseCoach)}
                  </li>
                ))}
              </ul>
              {plans.some((plan) => !plan.finished) ? (
                <p className="mt-2">Les plannings en cours ou à venir afficheront «&nbsp;La structure du club a changé&nbsp;: ce planning est à revoir.&nbsp;»</p>
              ) : null}
            </div>
          ) : null}
          {/* P4-270 — on ne refuse pas le geste (un gymnase qui ferme, ça arrive), on dit la
              VÉRITÉ du comportement : les matchs placés ici redeviennent « à placer », et le
              sous-ensemble déjà déclaré à la fédération devra être re-soumis. Une seule phrase,
              pas de doublon avec l'ancienne alerte des déclarés. */}
          {placedFixtures > 0 ? (
            <p className="mt-3 text-foreground">
              <strong>
                {placedFixtures} {placedFixtures > 1 ? "matchs prévus" : "match prévu"} dans ce gymnase {placedFixtures > 1 ? "redeviendront" : "redeviendra"} «&nbsp;à placer&nbsp;».
              </strong>
              {declaredFixtures > 0 ? (
                <>
                  {" "}
                  Dont {declaredFixtures} {declaredFixtures > 1 ? "déjà déclarés" : "déjà déclaré"}, à re-soumettre à la fédération.
                </>
              ) : null}
              {playedFixtures > 0 ? (
                <>
                  {" "}
                  Dont {playedFixtures} {playedFixtures > 1 ? "déjà joués" : "déjà joué"}.
                </>
              ) : null}
            </p>
          ) : null}
          {placedFixtures > 0 ? (
            <p className="mt-2 text-foreground">{DELETE_CONFIRM_TEXTS.venueUncheckAdvice}</p>
          ) : null}
          <p className={lines.length > 0 ? "mt-3 font-medium text-foreground" : "font-medium text-foreground"}>
            Cette action est définitive{affectsPeriodPlans ? ", y compris les réservations des plannings de période" : ""}.
          </p>
        </>
      )}
    </>
  );

  return (
    <ConfirmDialog
      open={open}
      title={`Supprimer «\u00A0${entityName}\u00A0»\u00A0?`}
      description={description}
      confirmLabel={confirmLabel}
      destructive
      // Confirmer sans savoir ce qu'on détruit — ou alors que le serveur refusera — n'est
      // jamais offert.
      confirmDisabled={blocked || impactLoading || impactFailed}
      confirmPhrase={strong ? "supprimer" : undefined}
      onConfirm={() => onConfirm(impact?.confirmToken)}
      onCancel={onCancel}
    />
  );
}
