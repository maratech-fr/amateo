# language: fr
Fonctionnalité: La génération du planning de saison aboutit
  Un club dont la saison est saisie obtient un planning : le solveur répond et
  le plan est complet. C'est le contrôle de bout en bout du rail de génération —
  de la demande jusqu'au planning terminé, en passant par le moteur de calcul.
  Le planning de saison a ses cases : une équipe ou un gymnase décoché n'y reçoit
  aucune séance, et le recocher l'y ramène.

  Scénario: Le club de démonstration génère son planning de saison
    Étant donné le club de démonstration et son gestionnaire connecté
    Et le planning de saison en vigueur est rouvert pour la durée du scénario
    Quand je lance la génération du planning de saison
    Alors la génération aboutit avec le statut « COMPLETED »

  Plan du scénario: Décocher une équipe ou un gymnase du planning de saison le sort de la génération ; le recocher l'y ramène
    Une équipe décochée reste dans le club, avec ses matchs ; les autres équipes gardent toutes leurs séances.
    Sur un petit club réaliste (palier 60 s).
    Étant donné un petit club dont le planning de saison est en vigueur, et un match de « U17F1 » samedi
    Et je décoche <objet> du planning de saison
    Quand je génère le planning de saison du petit club
    Alors <verdict>
    Et chaque autre équipe a toutes ses séances
    Et « U17F1 » garde son match de samedi
    Quand je recoche <objet> et régénère
    Alors <retour>

    Exemples:
      | objet                      | verdict                                                           | retour                              |
      | l'équipe « U17F1 »         | « U17F1 » n'a aucune séance                                       | « U17F1 » a ses 2 séances           |
      | le gymnase « Gymnase Sud » | aucune séance n'est au « Gymnase Sud », qui ne part pas au moteur | le « Gymnase Sud » repart au moteur |
