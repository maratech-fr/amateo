import { AlertTriangle, Plus, Sparkles, Trash2 } from "lucide-react";
import { type FormEvent, type ReactNode, useEffect, useRef, useState } from "react";

import { Button } from "@/shared/components/ui/button";
import { EmptyHint } from "@/shared/components/ui/empty-hint";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { Spinner } from "@/shared/components/ui/spinner";
import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";
import { DeleteConfirm } from "@/shared/components/ui/delete-confirm";
import { Input } from "@/shared/components/ui/input";
import { AccordionSection } from "@/shared/components/ui/accordion";
import { ReadOnlyFieldset } from "@/shared/components/ui/read-only-fieldset";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { Select } from "@/shared/components/ui/select";
import { StatusPill } from "@/shared/components/ui/badge";
import { VenueSelect } from "@/shared/components/ui/venue-select";
import { nextVenueColor } from "@/shared/lib/color";
import { readState } from "@/shared/lib/readState";
import { toast } from "@/shared/stores/toastStore";

import { SeasonWriteOnly } from "@/shared/session/ManagerOnly";
import { useCanWrite } from "@/shared/session/canWrite";
import { useMe, useWorkingSeason } from "@/shared/session/queries";

import type { FfbbSalle } from "@/features/wizard/api";
import { useTeams } from "@/shared/structure/teams";
import { useCreateVenue, useDeleteVenue, useUpdateVenue, useVenues, type Venue } from "@/shared/structure/venues";
import { DAYS, hhmm } from "@/features/wizard/lib/days";
import { filterSalles } from "@/features/wizard/lib/salleSuggestions";
import { useDeletionImpact, useFfbbSalles, useFfbbSallesByName, useFfbbSallesProches, useLocateVenue, useReservations, useVenueGeoCheck, useVenueSlots } from "@/features/wizard/queries";
import { venueGeoAlertMessage } from "@/features/wizard/lib/venueGeoAlert";
import { WIZARD_TEXTS } from "@/features/wizard/texts";
import { AssociateSalleModal } from "@/features/wizard/steps/AssociateSalleModal";
import { SalleResultRow } from "@/features/wizard/steps/SalleResultRow";
import { ParcImportModal } from "@/features/wizard/parcImport/ParcImportModal";
import { VenueGeocodeField } from "@/features/wizard/steps/VenueGeocodeField";
import { splitCascadePreview, type SplitCascadePreview } from "@/features/wizard/lib/reservationSlots";

const HEX_RE = /^#[0-9a-fA-F]{6}$/;

/** Seuil de la recherche par nom dans la FFBB — même valeur que le serveur (#20). */
const MIN_NAME_SEARCH_LENGTH = 3;

/** Neutral grey fallback when a venue has no colour set yet. */
const DEFAULT_VENUE_COLOR = "#666666";

/** Colour swatch + free hex field; both apply immediately, no Enter needed. */
export function ColorField({ venue, onApply }: { venue: Venue; onApply: (color: string) => void }) {
  const current = venue.color ?? DEFAULT_VENUE_COLOR;
  const [hex, setHex] = useState(current);
  // The native colour picker fires onChange CONTINUOUSLY while dragging — persisting
  // a PUT per step races the Doctrine @Version lock ("optimistic lock failed"). Keep
  // the live preview immediate (setHex) but debounce the write to the settled colour.
  // On unmount (leaving the step, switching gyms) we FLUSH the pending colour so a
  // last-second edit is never dropped. onApply is read through a ref to avoid a
  // stale closure.
  const applyTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const pending = useRef<string | null>(null);
  const onApplyRef = useRef(onApply);
  useEffect(() => {
    onApplyRef.current = onApply;
  }, [onApply]);
  // Reflect an EXTERNAL colour change (refetch, concurrent update) in the field —
  // but only when the user is not mid-edit (no pending write), so it never
  // clobbers what is being typed.
  useEffect(() => {
    if (null === pending.current) {
      setHex(venue.color ?? DEFAULT_VENUE_COLOR);
    }
  }, [venue.color]);

  const flush = () => {
    if (null !== applyTimer.current) {
      clearTimeout(applyTimer.current);
      applyTimer.current = null;
    }
    if (null !== pending.current) {
      onApplyRef.current(pending.current);
      pending.current = null;
    }
  };
  useEffect(() => flush, []);

  const commit = (value: string) => {
    setHex(value);
    if (HEX_RE.test(value)) {
      pending.current = value;
      if (null !== applyTimer.current) {
        clearTimeout(applyTimer.current);
      }
      applyTimer.current = setTimeout(flush, 300);
    }
  };
  return (
    <div className="flex items-center gap-1">
      <input
        aria-label={WIZARD_TEXTS.venueColorLabel}
        type="color"
        className="size-9 shrink-0 rounded border border-input bg-background"
        value={HEX_RE.test(hex) ? hex : current}
        onChange={(e) => commit(e.target.value)}
      />
      <Input aria-label={WIZARD_TEXTS.venueColorHexLabel} className="h-9 w-24 font-mono text-xs" value={hex} placeholder="#3498DB" onChange={(e) => commit(e.target.value)} />
    </div>
  );
}

interface VenueIdentityEditorProps {
  /** Ce que l'écran hôte rend sous la fiche du gymnase choisi (au Wizard : sa grille). */
  planColumns?: (venue: Venue) => ReactNode;
  /** `read` : ni ajout, ni import, ni modification de la fiche d'un gymnase. */
  structure: "edit" | "read";
  canDelete: boolean;
  /** Le gymnase choisi, quand l'écran hôte le pilote (lien profond, matrice des trajets). */
  selectedId?: string;
  /** Appelé à chaque changement de gymnase choisi : sélection dans la liste, gymnase tout juste créé. */
  onSelectedIdChange?: (venueId: string) => void;
  /** La sous-ligne d'un gymnase dans le sélecteur, quand le planning ouvert en dit l'état (plan de période). */
  pickerSub?: (venue: Venue) => string | undefined;
}

/**
 * L'identité des gymnases du club (nom, couleur, terrain divisible, salle fédérale, adresse), sans
 * la grille des créneaux : montée par « Structure du club » (onglet Gymnases) et par l'étape
 * Gymnases du Wizard du planning de saison, qui y ajoute la grille par `planColumns`. Un Membre la
 * lit : aucune saisie, aucune recherche FFBB ni contrôle de position (appels sortants désarmés).
 */
export function VenueIdentityEditor({ planColumns, structure, canDelete, selectedId: hostSelectedId, onSelectedIdChange, pickerSub }: VenueIdentityEditorProps) {
  const structureReadOnly = "read" === structure;
  const { data: venues = [], isSuccess: venuesLoaded } = useVenues();
  // Accordéon « Ajouter un gymnase » (demande fondateur 2026-08-05 : l'encart prenait trop de
  // place). Tant que le gestionnaire n'y a pas touché, il est ouvert pour un club sans gymnase, et
  // lui seul. Un ajout RÉUSSI le referme, quel que soit le chemin ; un échec le laisse ouvert.
  const [addOpenChoice, setAddOpenChoice] = useState<boolean | null>(null);
  const addOpen = addOpenChoice ?? 0 === venues.length;
  // La grille des créneaux n'est pas ici, mais rendre un gymnase indivisible la touche : l'aperçu de
  // cette cascade lit les créneaux et les réservations du gymnase.
  const { data: slots = [] } = useVenueSlots();
  const { data: reservations = [] } = useReservations();
  // Contrôle de cohérence de position (verdict SERVEUR) : les gymnases FFBB dont le point
  // enregistré paraît incohérent avec l'adresse fédérale. Le front ne fait qu'AFFICHER (bandeau
  // sur la fiche + pastille « À vérifier » dans la liste) — aucune règle recalculée ici.
  const { data: geoAlerts = [] } = useVenueGeoCheck();
  const geoAlertById = new Map(geoAlerts.map((a) => [a.venueId, a] as const));
  const create = useCreateVenue();
  const update = useUpdateVenue();
  // P4-279 — le PUT géo passe par son hook dédié : il confirme « Position enregistrée » au niveau
  // hook (toast de succès), là où `useUpdateVenue` (renommage, couleur, divisible) reste muet.
  const locate = useLocateVenue();
  const delVenue = useDeleteVenue();

  // Chantier G — l'import du parc par IA (onboarding), même porte d'entrée que côté Équipes. Le
  // prompt embarque le périmètre DÉJÀ saisi (équipes/gymnases/coachs), d'où les deux lectures voisines.
  const [parcOpen, setParcOpen] = useState(false);
  const { data: parcTeams = [] } = useTeams();
  const parcSeasonId = useWorkingSeason()?.id;

  const [name, setName] = useState("");
  const [addError, setAddError] = useState<string | null>(null);
  const nameRef = useRef<HTMLInputElement>(null);
  // --- Autocomplétion salles FFBB (P2-20) ---
  const { data: me } = useMe();
  // Un Membre lit les gymnases : aucune saisie, aucune recherche FFBB (appel sortant) déclenchée.
  const canWrite = useCanWrite();
  const canEdit = canWrite && !structureReadOnly;
  const parcClubId = me?.club?.id;
  // CP de recherche : celui du club par défaut, modifiable (une salle peut être
  // dans la commune voisine — l'index FFBB ne lie les salles qu'aux communes).
  const [salleCp, setSalleCp] = useState<string | null>(null);
  const cp = salleCp ?? me?.club?.postalCode ?? "";
  const sallesQuery = useFfbbSalles(cp, canEdit);
  const [nameFocused, setNameFocused] = useState(false);
  // La salle choisie dans la liste : son ancrage FFBB (numéro fédéral + GPS)
  // part avec la création. TOUT changement manuel du nom l'efface — un gymnase
  // renommé à la main n'est plus, de façon sûre, cette salle-là.
  const [pendingSalle, setPendingSalle] = useState<FfbbSalle | null>(null);
  const suggestions = nameFocused && null === pendingSalle ? filterSalles(sallesQuery.data?.salles ?? [], name) : [];
  // P2-21 lot D — « cochez vos gymnases parmi ceux d'à côté » (§6.9, validé 9/9
  // sur BCCL). radius null = AUTO (3→20 km jusqu'à ~5 salles, côté serveur).
  const [nearbyRadius, setNearbyRadius] = useState<number | null>(null);
  const nearbyQuery = useFfbbSallesProches(nearbyRadius, canEdit);
  // « Déjà ajouté » se reconnaît au NUMÉRO fédéral, pas au nom : le gestionnaire
  // renomme ses salles (« ADN », « JDR ») — un rapprochement par libellé échouerait.
  const importedRefs = new Set(venues.map((v) => v.externalRef).filter((r): r is string => null != r));
  // Le champ « Nom du gymnase » FILTRE les salles à l'écran en direct (demande
  // fondateur : un seul geste — je tape, ça filtre ; inconnu → j'ajoute avec +).
  const norm = (v: string) => v.toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "");
  const nearbyFilter = norm(name.trim());
  const filteredNearby = (nearbyQuery.data?.salles ?? []).filter(
    (salle) => "" === nearbyFilter || norm(`${salle.name} ${salle.address ?? ""} ${salle.city ?? ""}`).includes(nearbyFilter),
  );
  // Retour Rillieux #20 — recherche par NOM dans TOUTE la FFBB, en dernier recours quand le nom
  // saisi n'est NI dans la commune NI à proximité (le gymnase « Mont Blanc » de Rillieux, absent
  // des deux, avait dû être créé à la main SANS adresse → 0 trajet). Le hook est best-effort
  // (502 muet), actif ≥ 3 caractères, débouncé (`queries.ts`) ; on ne l'alimente QUE quand il a
  // un rôle (nom assez long, pas déjà résolu par une suggestion, et introuvable localement) —
  // sinon il reste désactivé et la saisie libre au-dessus demeure le chemin normal.
  const nameTrimmed = name.trim();
  const nameNorm = norm(nameTrimmed);
  const matchesLocally =
    "" !== nameNorm &&
    [...(sallesQuery.data?.salles ?? []), ...(nearbyQuery.data?.salles ?? [])].some((salle) => norm(salle.name).includes(nameNorm));
  const showNameSearch = nameTrimmed.length >= MIN_NAME_SEARCH_LENGTH && null === pendingSalle && !matchesLocally;
  const nameSearch = useFfbbSallesByName(showNameSearch ? nameTrimmed : "");
  const nameSearchRead = readState(nameSearch);
  const nameSearchResults = showNameSearch ? (nameSearch.data?.salles ?? []) : [];
  // Le gymnase choisi : piloté par l'écran hôte quand il le donne, sinon tenu ici.
  const [ownSelectedId, setOwnSelectedId] = useState("");
  const selectedId = hostSelectedId ?? ownSelectedId;
  const select = (venueId: string) => {
    setOwnSelectedId(venueId);
    onSelectedIdChange?.(venueId);
  };
  // Le nom tapé pour un gymnase ne vaut que pour lui : changer de gymnase ne l'écrit jamais sur un autre.
  const [venueName, setVenueName] = useState<{ venueId: string; value: string }>({ venueId: "", value: "" });
  // Capture the venue at click time — the dropdown selection may change before
  // the user confirms, and we must delete the venue the dialog is about.
  const [pendingDeleteVenue, setPendingDeleteVenue] = useState<Venue | null>(null);
  // v2 cohérence canSplit — décocher « terrain divisible » sur un gymnase dont des créneaux
  // accueillent 2 équipes ou plus est une cascade destructive (créneaux ramenés à 1, réservations
  // vidées). On CONFIRME avant. Le venue est capturé au clic (la sélection peut changer avant l'OK).
  const [pendingSplitOff, setPendingSplitOff] = useState<{ venue: Venue; preview: SplitCascadePreview } | null>(null);
  // Associer / Dissocier une salle FFBB, sur la carte du gymnase : confirmés, puis défaits par le toast.
  const [associatingVenue, setAssociatingVenue] = useState<Venue | null>(null);
  const [pendingAssociate, setPendingAssociate] = useState<{ salle: FfbbSalle; venue: Venue } | null>(null);
  const [pendingDissociate, setPendingDissociate] = useState<Venue | null>(null);
  // Colours assigned to gyms created faster than the venues query refetches, so
  // rapid successive adds don't all pick VENUE_PALETTE[0] off the stale list.
  // Pruned once a colour actually lands in the venue list.
  const pendingColorsRef = useRef<string[]>([]);

  // Résolution du gymnase affiché dans la carte d'édition. Priorité : l'id sélectionné trouvé
  // dans la liste (éventuellement périmée) → le gymnase TOUT JUSTE CRÉÉ porté par la mutation
  // tant que la liste n'a pas re-fetché (son id correspond à la sélection qu'on vient de poser) →
  // le premier gymnase. Le palier du milieu est ce qui empêche la carte d'afficher le gymnase
  // PRÉCÉDENT juste après un ajout : `selectedId` pointe déjà sur le gymnase neuf, mais `venues`
  // ne l'a pas encore re-fetché, donc `venues.find` rend `undefined` et l'ancien `?? venues[0]`
  // retombait sur le premier gymnase de la liste (P4-339).
  const selected =
    (selectedId ? venues.find((v) => v.id === selectedId) : null) ??
    (selectedId && create.data?.id === selectedId ? create.data : null) ??
    venues[0] ??
    null;
  const selectedGeoAlert = null === selected ? undefined : geoAlertById.get(selected.id);
  const venueSlots = null === selected ? [] : slots.filter((s) => s.venueId === selected.id);

  // Drop pending colours that the refetched venue list now carries.
  useEffect(() => {
    const persisted = new Set(venues.map((v) => v.color?.toLowerCase()).filter((c): c is string => undefined !== c && null !== c));
    pendingColorsRef.current = pendingColorsRef.current.filter((c) => !persisted.has(c.toLowerCase()));
  }, [venues]);

  // P3-16 — l'impact vient du serveur, et seulement quand une suppression attend confirmation.
  const venueImpact = useDeletionImpact("venue", pendingDeleteVenue?.id ?? null);

  const onVenueCreated = (created: Venue) => {
    select(created.id);
    toast.success(WIZARD_TEXTS.venueAdded(created.name));
    setAddOpenChoice(false);
  };

  // Le champ ne se vide qu'une fois l'ajout réussi : après un échec, le nom reste à corriger.
  const onVenueCreatedFromField = (created: Venue) => {
    setName("");
    setPendingSalle(null);
    onVenueCreated(created);
  };

  // L'« Annuler » du toast rend le numéro fédéral et la position d'avant le geste : le serveur efface
  // ce qui n'est pas fourni quand `externalRef` est vide, et une valeur fournie l'emporte.
  const restoreAnchor = (venue: Venue) =>
    update.mutate({ id: venue.id, body: { name: venue.name, externalRef: venue.externalRef ?? "", address: venue.address, latitude: venue.latitude, longitude: venue.longitude } });

  const confirmAssociate = ({ salle, venue }: { salle: FfbbSalle; venue: Venue }) =>
    update.mutate(
      { id: venue.id, body: { name: venue.name, color: venue.color, canSplit: venue.canSplit, externalRef: salle.externalRef, address: venue.address || salle.address, latitude: salle.latitude, longitude: salle.longitude } },
      { onSuccess: () => toast.success(WIZARD_TEXTS.salleLinkedToVenue(salle.name, venue.name), { replaces: `venue-anchor-${venue.id}`, action: { label: WIZARD_TEXTS.undoAction, onClick: () => restoreAnchor(venue) } }) },
    );

  const confirmDissociate = (venue: Venue) =>
    update.mutate(
      { id: venue.id, body: { name: venue.name, externalRef: "" } },
      { onSuccess: () => toast.success(WIZARD_TEXTS.venueDissociated(venue.name), { replaces: `venue-anchor-${venue.id}`, action: { label: WIZARD_TEXTS.undoAction, onClick: () => restoreAnchor(venue) } }) },
    );

  const addVenue = (event: FormEvent) => {
    event.preventDefault();
    if ("" === name.trim()) {
      // Silent no-op was frustrating: surface why + jump to the empty field.
      setAddError(WIZARD_TEXTS.venueNameRequired);
      nameRef.current?.focus();
      return;
    }
    // Anti-doublon (retour fondateur 2026-08-05 : « je peux quand même ajouter à
    // nouveau, c'est pas logique ») — une salle FFBB déjà LIÉE à un gymnase ne se
    // ré-ajoute pas, et un nom déjà pris non plus (l'existant se renomme/associe).
    if (null !== pendingSalle && null !== pendingSalle.externalRef && importedRefs.has(pendingSalle.externalRef)) {
      setAddError(WIZARD_TEXTS.salleAlreadyLinked);
      return;
    }
    if (venues.some((v) => norm(v.name) === norm(name.trim()))) {
      setAddError(WIZARD_TEXTS.venueNameTaken);
      return;
    }
    setAddError(null);
    // Select the freshly created venue so the slot grid targets it — otherwise
    // the selection stays on the previous gym and slots land on the wrong one.
    // A new gym gets a distinct rainbow colour by default (not flat grey); count
    // in-flight assignments so rapid adds don't collide on the same palette hue.
    const color = nextVenueColor([...venues.map((v) => v.color), ...pendingColorsRef.current]);
    pendingColorsRef.current.push(color);
    // Ancrage FFBB si le nom vient d'une suggestion (P2-20) — sinon création
    // libre, strictement comme avant.
    const anchor = null !== pendingSalle ? { externalRef: pendingSalle.externalRef, latitude: pendingSalle.latitude, longitude: pendingSalle.longitude } : {};
    create.mutate(
      { name: name.trim(), color, canSplit: false, ...anchor },
      { onSuccess: onVenueCreatedFromField },
    );
    // Le curseur reste dans le champ tant que l'accordéon est ouvert (un ajout réussi le referme).
    nameRef.current?.focus();
  };

  // Retour Rillieux #20 — un clic sur un résultat de recherche par nom crée le gymnase en UN geste
  // AVEC son ancrage fédéral ET son adresse/position (patron de « à proximité », mais l'adresse part
  // aussi — sans quoi 0 trajet). L'anti-doublon est porté par le bouton lui-même (désactivé + « déjà
  // lié ✓ ») : une salle déjà liée n'arrive pas ici.
  const addSalleFromName = (salle: FfbbSalle) => {
    const color = nextVenueColor([...venues.map((v) => v.color), ...pendingColorsRef.current]);
    pendingColorsRef.current.push(color);
    create.mutate(
      { name: salle.name, color, canSplit: false, externalRef: salle.externalRef, address: salle.address, latitude: salle.latitude, longitude: salle.longitude },
      // Vider le champ referme le bloc de recherche (nom < 3) — le gymnase est créé.
      { onSuccess: onVenueCreatedFromField },
    );
  };

  return (
    <div>
      {/* Chantier G — import du parc par IA (onboarding), même porte d'entrée que l'étape Équipes. */}
      {structureReadOnly ? null : (
        <SeasonWriteOnly>
          <div className="mb-4">
            <Button variant="outline" size="sm" onClick={() => setParcOpen(true)}>
              <Sparkles className="size-4" />
              {WIZARD_TEXTS.importParcWithAi}
            </Button>
          </div>
        </SeasonWriteOnly>
      )}

      {venuesLoaded && canEdit ? (
      <AccordionSection
        title={WIZARD_TEXTS.addVenuesSectionTitle}
        open={addOpen}
        onToggle={setAddOpenChoice}
        className="mb-3"
      >
      <form onSubmit={addVenue} className="mb-2 rounded-lg border border-border bg-card p-3">
        <div className="flex items-end gap-2">
          <Input
            ref={nameRef}
            aria-label={WIZARD_TEXTS.venueNameLabel}
            aria-invalid={null !== addError}
            aria-describedby={null !== addError ? "venue-add-error" : undefined}
            placeholder={WIZARD_TEXTS.venueNameLabel}
            className={`flex-1 ${null !== addError ? "border-destructive focus-visible:ring-destructive" : ""}`}
            value={name}
            onFocus={() => setNameFocused(true)}
            onBlur={() => setNameFocused(false)}
            onChange={(e) => {
              setName(e.target.value);
              // Nom retouché à la main → l'ancrage FFBB de la suggestion tombe
              // (un gymnase renommé n'est plus, de façon sûre, cette salle-là).
              setPendingSalle(null);
              if (null !== addError) {
                setAddError(null);
              }
            }}
          />
          <Input
            aria-label={WIZARD_TEXTS.communeCodeLabel}
            title={WIZARD_TEXTS.communeCodeHelp}
            placeholder={WIZARD_TEXTS.cpPlaceholder}
            inputMode="numeric"
            maxLength={5}
            className="w-20"
            value={cp}
            onChange={(e) => setSalleCp(e.target.value.replace(/\D/g, ""))}
          />
          <Button type="submit" size="sm" disabled={create.isPending} className="shrink-0">
            <Plus className="size-3.5" />
            {WIZARD_TEXTS.addVenueButtonShort}
            {/* Séparateur explicite : sans lui, le calcul du nom accessible colle « Ajouter » au
                complément (« Ajouterun gymnase ») — l'espace de tête du span sr-only est rogné. */}
            {" "}
            <span className="sr-only">{WIZARD_TEXTS.addVenueButtonSrSuffix}</span>
          </Button>
        </div>
        {/* Suggestions FFBB (P2-20) — la liste PROPOSE, n'impose jamais : la
            saisie libre au-dessus marche comme avant. onMouseDown (pas onClick) :
            le blur du champ retirerait la liste avant que le clic n'aboutisse. */}
        {suggestions.length > 0 ? (
          <ul aria-label={WIZARD_TEXTS.sallesAtLabel(cp)} className="mt-2 max-h-48 overflow-y-auto rounded-md border border-border bg-background py-1 text-sm">
            {suggestions.map((salle) => {
              // Déjà lié à un gymnase du club : la ligne reste LISIBLE (nommer)
              // mais fermée au geste fautif — re-choisir referait un doublon.
              const linked = null !== salle.externalRef && importedRefs.has(salle.externalRef);
              return (
                <li key={`${salle.externalRef ?? salle.name}-${salle.address ?? ""}`}>
                  <button
                    type="button"
                    disabled={linked}
                    className="flex w-full items-baseline gap-2 px-2.5 py-1 text-left hover:bg-muted disabled:cursor-not-allowed disabled:opacity-60 disabled:hover:bg-transparent"
                    onMouseDown={(e) => {
                      e.preventDefault();
                      if (linked) return;
                      setName(salle.name);
                      setPendingSalle(salle);
                    }}
                  >
                    <span className="font-medium">{salle.name}</span>
                    {salle.address ? <span className="truncate text-xs text-muted-foreground">{salle.address}</span> : null}
                    {linked ? <span className="ml-auto shrink-0 text-xs text-muted-foreground">{WIZARD_TEXTS.alreadyLinkedTag}</span> : null}
                  </button>
                </li>
              );
            })}
          </ul>
        ) : null}
      </form>

      {/* AUD-A11Y-13 — `aria-invalid` disait « ce champ est fautif » sans jamais dire
          POURQUOI : le message existait à côté, non relié. Un lecteur d'écran l'annonce
          une fois par `role="alert"` (interruption), puis le champ redevient muet — on
          revient dessus, on sait que c'est faux, on ne sait plus ce qu'on doit corriger.
          `aria-describedby` le rattache : le motif se relit avec le champ, à volonté. */}
      {null !== addError ? (
        <p id="venue-add-error" role="alert" className="mb-3 text-sm text-destructive">
          {addError}
        </p>
      ) : null}

      {/* Retour Rillieux #20 — le nom saisi n'est ni dans la commune ni à proximité : on le cherche
          dans TOUTE la FFBB par son nom. Trouvé → un clic le crée AVEC son ancrage fédéral ET son
          adresse/position (sans quoi 0 trajet) ; absent → la saisie libre ci-dessus reste le chemin.
          Best-effort : chargement (Spinner) / vide (EmptyHint) / 502 (LoadErrorHint, discret). */}
      {showNameSearch ? (
        <div className="mb-3 rounded-lg border border-border bg-card p-3">
          <div className="mb-1 text-xs font-medium text-muted-foreground">{WIZARD_TEXTS.notFoundFfbbTitle}</div>
          <p className="mb-2 text-xs text-muted-foreground">{WIZARD_TEXTS.nameSearchHint}</p>
          {"loading" === nameSearchRead ? (
            <Spinner />
          ) : "failed" === nameSearchRead ? (
            <LoadErrorHint>{WIZARD_TEXTS.nameSearchError}</LoadErrorHint>
          ) : 0 === nameSearchResults.length ? (
            <EmptyHint>{WIZARD_TEXTS.nameSearchEmpty}</EmptyHint>
          ) : (
            <ul aria-label={WIZARD_TEXTS.nameSearchResultsLabel} className="flex max-h-44 flex-col gap-1 overflow-y-auto">
              {nameSearchResults.map((salle) => (
                <SalleResultRow
                  key={`${salle.externalRef ?? salle.name}-${salle.address ?? ""}`}
                  salle={salle}
                  venues={venues}
                  action={{ label: WIZARD_TEXTS.addTag, accessibleName: WIZARD_TEXTS.salleActionName(WIZARD_TEXTS.addTag, salle.name), disabled: create.isPending, onPick: addSalleFromName }}
                />
              ))}
            </ul>
          )}
        </div>
      ) : null}

      {/* P2-21 lot D — les gymnases d'à côté, un clic pour les ajouter. La liste
          PROPOSE, n'impose jamais ; le nom officiel se renomme ensuite à sa main. */}
      {(nearbyQuery.data?.salles.length ?? 0) > 0 ? (
        <div className="rounded-lg border border-border bg-card p-3">
          <div className="mb-2 flex flex-wrap items-center gap-2">
            <span className="text-xs font-medium text-muted-foreground">{WIZARD_TEXTS.nearbyVenuesTitle(nearbyQuery.data?.radiusKm ?? null)}</span>
            <Select aria-label={WIZARD_TEXTS.searchRadiusLabel} className="ml-auto text-xs" wrapperClassName="w-28" value={nearbyRadius ?? "auto"} onChange={(e) => setNearbyRadius("auto" === e.target.value ? null : Number(e.target.value))}>
              <option value="auto">{WIZARD_TEXTS.radiusAuto}</option>
              {[3, 5, 10, 20].map((km) => (
                <option key={km} value={km}>
                  {WIZARD_TEXTS.kmOption(km)}
                </option>
              ))}
            </Select>
          </div>
          <ul className="flex max-h-44 flex-col gap-1 overflow-y-auto">
            {0 === filteredNearby.length ? (
              <li className="text-xs text-muted-foreground">{WIZARD_TEXTS.noSalleMatches(name.trim())}</li>
            ) : null}
            {filteredNearby.map((salle) => (
              <SalleResultRow
                key={`${salle.externalRef ?? salle.name}-${salle.address ?? ""}`}
                salle={salle}
                venues={venues}
                action={{
                  label: WIZARD_TEXTS.addTag,
                  disabled: create.isPending,
                  onPick: (picked) => {
                    const color = nextVenueColor([...venues.map((v) => v.color), ...pendingColorsRef.current]);
                    pendingColorsRef.current.push(color);
                    create.mutate(
                      { name: picked.name, color, canSplit: false, externalRef: picked.externalRef, address: picked.address, latitude: picked.latitude, longitude: picked.longitude },
                      { onSuccess: onVenueCreated },
                    );
                  },
                }}
              />
            ))}
          </ul>
        </div>
      ) : null}
      </AccordionSection>
      ) : null}

      {null === selected ? (
        <EmptyHint>{WIZARD_TEXTS.noVenuesYet}</EmptyHint>
      ) : (
        <>
          {/* Selection row — pick WHICH gym to work on (kept visually separate
              from the edit card below so the two intents don't blur together). */}
          <div className="mb-3 flex flex-wrap items-center gap-2">
            <label className="text-sm font-medium" htmlFor="venue-picker">
              {WIZARD_TEXTS.venuePickerLabel}
            </label>
            {/* Pastille couleur dans chaque option ET le trigger — VenueSelect partagé (Listbox). */}
            <VenueSelect
              id="venue-picker"
              aria-label={WIZARD_TEXTS.venueSelectAria}
              className="h-9"
              wrapperClassName="w-60"
              venues={venues.map((v) => ({
                id: v.id,
                name: v.name,
                color: v.color ?? DEFAULT_VENUE_COLOR,
                sub: pickerSub?.(v),
                // Pastille « À vérifier » sur les gymnases dont la position paraît incohérente
                // (verdict serveur) — texte + icône, jamais la couleur seule.
                badge: geoAlertById.has(v.id) ? (
                  <StatusPill variant="warning" icon={<AlertTriangle className="size-3 text-warning" />}>
                    {WIZARD_TEXTS.toCheckTag}
                  </StatusPill>
                ) : undefined,
              }))}
              value={selected.id}
              onValueChange={select}
            />
          </div>

          {/* Edit card — properties of the SELECTED gym (distinct block). */}
          <div className="mb-3 rounded-lg border border-border bg-card p-3">
            <div className="mb-2 text-xs font-medium text-muted-foreground">{WIZARD_TEXTS.venueEditHeading(selected.name)}</div>
            <ReadOnlyFieldset readOnly={!canEdit} className="flex flex-wrap items-center gap-3">
              <ColorField key={`color-${selected.id}`} venue={selected} onApply={(color) => update.mutate({ id: selected.id, body: { name: selected.name, color, canSplit: selected.canSplit } })} />
              <Input
                aria-label={WIZARD_TEXTS.renameVenueLabel}
                className="h-9 w-56"
                defaultValue={selected.name}
                key={`name-${selected.id}`}
                onChange={(e) => setVenueName({ venueId: selected.id, value: e.target.value })}
                onBlur={() =>
                  venueName.venueId === selected.id &&
                  venueName.value.trim() &&
                  venueName.value !== selected.name &&
                  update.mutate({ id: selected.id, body: { name: venueName.value.trim(), color: selected.color, canSplit: selected.canSplit } })
                }
              />
              <label className="flex items-center gap-1 text-xs text-muted-foreground" title={WIZARD_TEXTS.splitVenueHelp}>
                <input
                  type="checkbox"
                  checked={selected.canSplit}
                  onChange={(e) => {
                    const next = e.target.checked;
                    // Décocher : si des créneaux du gymnase accueillent encore 2 équipes ou plus,
                    // on CONFIRME (cascade destructive) au lieu de muter directement. Cocher
                    // (false→true) n'a jamais de conséquence destructive → aucune modale.
                    if (!next) {
                      const preview = splitCascadePreview(venueSlots, reservations, selected.id);
                      if (preview.slots.length > 0) {
                        setPendingSplitOff({ venue: selected, preview });
                        return;
                      }
                    }
                    update.mutate({ id: selected.id, body: { name: selected.name, color: selected.color, canSplit: next } });
                  }}
                />
                {WIZARD_TEXTS.splitVenueLabel}
              </label>
              {canDelete ? (
                <SeasonWriteOnly>
                  <Button size="icon" variant="ghost" className="ml-auto size-8 text-destructive" onClick={() => setPendingDeleteVenue(selected)} title={WIZARD_TEXTS.deleteVenueLabel} aria-label={WIZARD_TEXTS.deleteVenueLabel}>
                    <Trash2 className="size-4" />
                  </Button>
                </SeasonWriteOnly>
              ) : null}
            </ReadOnlyFieldset>
            {/* P2-53 RMM-8 — adresse + géolocalisation. La géo alimente la matrice de trajet
                (bouton « Trajets entre gymnases » du pied de page). PUT partiel : n'écrit que
                address/lat/long, le reste du gymnase est préservé. */}
            <div className="mt-3 border-t border-border pt-3">
              {/* Contrôle de cohérence de position (verdict serveur) : quand le point enregistré
                  paraît incohérent avec l'adresse FFBB, on le dit ICI, au-dessus du champ géo — le
                  gestionnaire vérifie sur la carte ou colle les coordonnées exactes (déjà offerts
                  par le champ ci-dessous). L'alerte disparaît dès qu'il corrige. */}
              {undefined === selectedGeoAlert ? null : (
                <NoticeBanner
                  tone="warning"
                  role="status"
                  className="mb-3"
                  icon={<AlertTriangle className="size-4 text-warning" />}
                  message={venueGeoAlertMessage(selectedGeoAlert)}
                />
              )}
              {/* La salle FFBB se gère ici, sur le gymnase lui-même. Associer pose numéro fédéral + GPS + adresse
                  (si le gymnase n'en a pas) sans jamais renommer (le nom d'usage reste roi) ; Dissocier ne laisse que le nom. */}
              {structureReadOnly ? null : (
              <SeasonWriteOnly>
              {null != selected.externalRef ? (
                <div className="mb-3">
                  <Button variant="outline" size="sm" onClick={() => setPendingDissociate(selected)}>
                    {WIZARD_TEXTS.dissociateVenueButton(selected.name)}
                  </Button>
                </div>
              ) : (
                <div className="mb-3">
                  <Button variant="outline" size="sm" onClick={() => setAssociatingVenue(selected)}>
                    {WIZARD_TEXTS.associateVenueMenu(selected.name)}
                  </Button>
                </div>
              )}
              </SeasonWriteOnly>
              )}
              {/* La clé porte aussi la salle : le champ garde son état local (repli, saisie) et doit
                  repartir de zéro après Associer, Dissocier ou leur « Annuler ». */}
              <ReadOnlyFieldset readOnly={!canEdit}>
                <VenueGeocodeField
                  key={`geo-${selected.id}-${selected.externalRef ?? ""}`}
                  venue={selected}
                  onLocate={({ address, latitude, longitude }) => locate.mutate({ id: selected.id, body: { name: selected.name, address, latitude, longitude } })}
                />
              </ReadOnlyFieldset>
            </div>
          </div>

          {planColumns?.(selected)}
        </>
      )}

      <DeleteConfirm
        open={pendingDeleteVenue !== null}
        entityName={pendingDeleteVenue?.name ?? ""}
        affectsPeriodPlans
        // P3-16 : plus aucun compte deviné depuis le cache — le serveur dit ce qu'il détruit.
        impact={venueImpact.data ?? undefined}
        impactLoading={venueImpact.isPending && null !== pendingDeleteVenue}
        impactFailed={venueImpact.isError}
        onCancel={() => setPendingDeleteVenue(null)}
        onConfirm={(confirm) => {
          if (pendingDeleteVenue) {
            delVenue.mutate({ id: pendingDeleteVenue.id, confirm });
          }
          setPendingDeleteVenue(null);
        }}
      />

      {/* v2 cohérence canSplit — confirmation avant de rendre un gymnase indivisible alors que des
          créneaux y accueillent 2 équipes ou plus. Confirmer → mutation avec confirmSplitCascade.
          Le 422 backend reste le filet si cette modale est contournée. */}
      <ConfirmDialog
        open={pendingSplitOff !== null}
        title={pendingSplitOff ? WIZARD_TEXTS.makeIndivisibleTitle(pendingSplitOff.venue.name) : ""}
        confirmLabel={WIZARD_TEXTS.makeIndivisibleConfirm}
        description={
          pendingSplitOff ? (
            <>
              {WIZARD_TEXTS.splitCascadeDescription}
              <ul className="mt-2 list-disc space-y-0.5 pl-5">
                {pendingSplitOff.preview.slots.map((s) => (
                  <li key={s.id}>
                    {DAYS.find((d) => d.n === s.dayOfWeek)?.label ?? ""} {hhmm(s.startTime)}
                  </li>
                ))}
              </ul>
              {pendingSplitOff.preview.reservationCount > 0 ? (
                <p className="mt-3 font-medium text-foreground">{WIZARD_TEXTS.reservationsEmptied(pendingSplitOff.preview.reservationCount)}</p>
              ) : null}
            </>
          ) : undefined
        }
        onCancel={() => setPendingSplitOff(null)}
        onConfirm={() => {
          if (pendingSplitOff) {
            update.mutate({
              id: pendingSplitOff.venue.id,
              body: { name: pendingSplitOff.venue.name, color: pendingSplitOff.venue.color, canSplit: false, confirmSplitCascade: true },
            });
          }
          setPendingSplitOff(null);
        }}
      />

      <AssociateSalleModal
        venue={associatingVenue}
        venues={venues}
        onClose={() => setAssociatingVenue(null)}
        onPick={(salle) => {
          if (null !== associatingVenue) {
            setPendingAssociate({ salle, venue: associatingVenue });
          }
          setAssociatingVenue(null);
        }}
      />

      <ConfirmDialog
        open={null !== pendingAssociate}
        destructive={false}
        title={null !== pendingAssociate ? WIZARD_TEXTS.associateVenueTitle(pendingAssociate.salle.name, pendingAssociate.venue.name) : ""}
        description={
          null !== pendingAssociate ? (
            <>
              {"" === WIZARD_TEXTS.associateVenueAddress(pendingAssociate.salle) ? null : <p className="mb-2 font-medium text-foreground">{WIZARD_TEXTS.associateVenueAddress(pendingAssociate.salle)}</p>}
              <p>{null === pendingAssociate.salle.latitude || null === pendingAssociate.salle.longitude ? WIZARD_TEXTS.associateVenueDescriptionNoGps : WIZARD_TEXTS.associateVenueDescription}</p>
            </>
          ) : undefined
        }
        confirmLabel={WIZARD_TEXTS.associateVenueConfirm}
        onCancel={() => setPendingAssociate(null)}
        onConfirm={() => {
          if (null !== pendingAssociate) {
            confirmAssociate(pendingAssociate);
          }
          setPendingAssociate(null);
        }}
      />

      <ConfirmDialog
        open={null !== pendingDissociate}
        title={null !== pendingDissociate ? WIZARD_TEXTS.dissociateVenueTitle(pendingDissociate.name) : ""}
        description={WIZARD_TEXTS.dissociateVenueDescription}
        confirmLabel={WIZARD_TEXTS.dissociateVenueConfirm}
        onCancel={() => setPendingDissociate(null)}
        onConfirm={() => {
          if (null !== pendingDissociate) {
            confirmDissociate(pendingDissociate);
          }
          setPendingDissociate(null);
        }}
      />

      {/* Chantier G — la modale d'import du parc par IA, montée club + saison connus (onboarding). */}
      {parcOpen && undefined !== parcClubId && undefined !== parcSeasonId ? (
        <ParcImportModal
          origin="venues"
          clubId={parcClubId}
          seasonId={parcSeasonId}
          teams={parcTeams.map((t) => ({ id: t.id, name: t.name }))}
          venues={venues.map((v) => ({ id: v.id, name: v.name }))}
          club={{ name: me?.club?.name, city: me?.club?.city ?? undefined }}
          onClose={() => setParcOpen(false)}
        />
      ) : null}
    </div>
  );
}
