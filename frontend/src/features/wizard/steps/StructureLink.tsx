import { Link } from "react-router";

import { SeasonWriteOnly } from "@/shared/session/ManagerOnly";

import { WIZARD_TEXTS } from "../texts";

/**
 * Ce que l'étape ne fait pas se fait dans « Structure du club » (lot 6, E3) : supprimer, une fois le parcours guidé
 * fini ; créer et renommer aussi, dans une période. Réservé à qui peut écrire.
 */
export function StructureLink({ lead }: { lead: string }) {
  return (
    <SeasonWriteOnly>
      <p className="mb-3 text-sm text-muted-foreground">
        {lead}{" "}
        <Link className="text-accent hover:underline" to="/structure">
          {WIZARD_TEXTS.structureLink}
        </Link>
        .
      </p>
    </SeasonWriteOnly>
  );
}
