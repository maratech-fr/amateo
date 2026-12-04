import { Info, Route } from "lucide-react";
import { useState } from "react";
import { useSearchParams } from "react-router";

import { TravelMatrixModal } from "@/features/wizard/steps/TravelMatrixModal";
import { WIZARD_TEXTS } from "@/features/wizard/texts";
import { Button } from "@/shared/components/ui/button";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { PageHeader } from "@/shared/components/ui/page-header";
import { FullPageSpinner } from "@/shared/components/ui/spinner";
import { TabPanel, Tabs } from "@/shared/components/ui/tabs";
import { readState } from "@/shared/lib/readState";
import { useMe, useWorkingSeason } from "@/shared/session/queries";
import { ReadOnlyNotice } from "@/shared/session/ReadOnlyNotice";
import { useCoaches } from "@/shared/structure/coaches";
import { useTeams } from "@/shared/structure/teams";
import { useVenues } from "@/shared/structure/venues";

import { PeopleEditor } from "./PeopleEditor";
import { StructureRecap } from "./StructureRecap";
import { STRUCTURE_TEXTS } from "./texts";
import { TeamsEditor } from "./TeamsEditor";
import { VenueIdentityEditor } from "./VenueIdentityEditor";

type StructureTab = "equipes" | "gymnases" | "personnes";

const TABS: { id: StructureTab; label: string }[] = [
  { id: "equipes", label: STRUCTURE_TEXTS.tabTeams },
  { id: "gymnases", label: STRUCTURE_TEXTS.tabVenues },
  { id: "personnes", label: STRUCTURE_TEXTS.tabPeople },
];

const ID_PREFIX = "structure";

const isTab = (value: string | null): value is StructureTab => TABS.some((tab) => tab.id === value);

/**
 * « Structure du club » (`/structure`, menu du compte) : les équipes, les gymnases et les personnes
 * du club, hors de tout planning. L'onglet ouvert est porté par l'URL (`?onglet=`) et survit au
 * rechargement. Un Membre lit les trois onglets (`ReadOnlyNotice`) ; chaque éditeur réserve ses
 * gestes au gestionnaire. Une liste qui n'a pas pu se lire s'affiche comme un échec, jamais comme
 * un club vide (`readState`). Une saison quittée que la tâche de nuit a vidée de ses contacts
 * (`/api/me`, `seasons[].contactsCleared`) le dit au-dessus des onglets.
 */
export function StructurePage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const requested = searchParams.get("onglet");
  const active: StructureTab = isTab(requested) ? requested : "equipes";
  const season = useWorkingSeason();
  const contactsCleared = true === season?.isReadonly && season.contactsCleared;
  const { data: me } = useMe();
  // Le récapitulatif accompagne le club qui n'a jamais généré ; une saison archivée n'en a pas.
  const showRecap = undefined !== me && true !== season?.isReadonly && true !== me.seasonPlan?.hasFinishedVersion;

  const selectTab = (id: string) => {
    if (isTab(id)) {
      setSearchParams({ onglet: id }, { replace: true });
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader title={STRUCTURE_TEXTS.pageTitle} screen="/structure" />
      <ReadOnlyNotice />
      {contactsCleared ? <NoticeBanner tone="muted" role="status" icon={<Info className="size-4" />} message={STRUCTURE_TEXTS.quittedSeasonNotice} /> : null}
      {showRecap ? <StructureRecap /> : null}
      <Tabs tabs={TABS} activeTab={active} onTabChange={selectTab} ariaLabel={STRUCTURE_TEXTS.tabsLabel} idPrefix={ID_PREFIX} />
      <TabPanel tabId={active} idPrefix={ID_PREFIX} active>
        {"equipes" === active ? <TeamsTab /> : null}
        {"gymnases" === active ? <VenuesTab /> : null}
        {"personnes" === active ? <PeopleTab /> : null}
      </TabPanel>
    </div>
  );
}

function TeamsTab() {
  const query = useTeams();
  const state = readState(query);
  if ("loading" === state) {
    return <FullPageSpinner />;
  }
  if ("failed" === state) {
    return <LoadErrorHint onRetry={() => void query.refetch()}>{STRUCTURE_TEXTS.teamsLoadError}</LoadErrorHint>;
  }
  return <TeamsEditor structure="edit" canDelete />;
}

/** Les trajets entre gymnases se règlent ici, dès deux gymnases (matrice `TravelMatrixModal`, partagée avec le Wizard). */
function VenuesTab() {
  const query = useVenues();
  const state = readState(query);
  const [matrixOpen, setMatrixOpen] = useState(false);
  // « Situer » un gymnase depuis la matrice le sélectionne dans l'éditeur.
  const [selectedId, setSelectedId] = useState<string | undefined>(undefined);
  if ("loading" === state) {
    return <FullPageSpinner />;
  }
  if ("failed" === state) {
    return <LoadErrorHint onRetry={() => void query.refetch()}>{STRUCTURE_TEXTS.venuesLoadError}</LoadErrorHint>;
  }
  return (
    <div className="space-y-4">
      {(query.data?.length ?? 0) >= 2 ? (
        <div className="flex justify-end">
          <Button size="sm" variant="outline" onClick={() => setMatrixOpen(true)}>
            <Route className="size-4" />
            {WIZARD_TEXTS.venueTravelButton}
          </Button>
        </div>
      ) : null}
      <VenueIdentityEditor structure="edit" canDelete selectedId={selectedId} onSelectedIdChange={setSelectedId} />
      {matrixOpen ? (
        <TravelMatrixModal
          onClose={() => setMatrixOpen(false)}
          onLocateVenue={(id) => {
            setSelectedId(id);
            setMatrixOpen(false);
          }}
        />
      ) : null}
    </div>
  );
}

function PeopleTab() {
  const query = useCoaches();
  const state = readState(query);
  if ("loading" === state) {
    return <FullPageSpinner />;
  }
  if ("failed" === state) {
    return <LoadErrorHint onRetry={() => void query.refetch()}>{STRUCTURE_TEXTS.peopleLoadError}</LoadErrorHint>;
  }
  return <PeopleEditor canDelete />;
}
