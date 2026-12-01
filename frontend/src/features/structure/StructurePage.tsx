import { Info } from "lucide-react";
import { useSearchParams } from "react-router";

import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { PageHeader } from "@/shared/components/ui/page-header";
import { FullPageSpinner } from "@/shared/components/ui/spinner";
import { TabPanel, Tabs } from "@/shared/components/ui/tabs";
import { readState } from "@/shared/lib/readState";
import { useWorkingSeason } from "@/shared/session/queries";
import { ReadOnlyNotice } from "@/shared/session/ReadOnlyNotice";
import { useCoaches } from "@/shared/structure/coaches";
import { useTeams } from "@/shared/structure/teams";
import { useVenues } from "@/shared/structure/venues";

import { PeopleEditor } from "./PeopleEditor";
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

function VenuesTab() {
  const query = useVenues();
  const state = readState(query);
  if ("loading" === state) {
    return <FullPageSpinner />;
  }
  if ("failed" === state) {
    return <LoadErrorHint onRetry={() => void query.refetch()}>{STRUCTURE_TEXTS.venuesLoadError}</LoadErrorHint>;
  }
  return <VenueIdentityEditor structure="edit" canDelete />;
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
