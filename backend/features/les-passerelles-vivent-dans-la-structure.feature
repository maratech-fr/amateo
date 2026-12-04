# language: fr
Fonctionnalité: Les passerelles vivent dans la structure
  Une passerelle relie deux équipes de la saison : elles ne s'entraînent pas en même temps, ou
  s'enchaînent. Elle se crée, se modifie et se supprime dans la structure du club, jamais dans un
  planning. Chaque planning en porte une case : cochée, il la respecte ; décochée, il l'ignore. Un
  planning validé ne change pas en silence : une passerelle créée ensuite y arrive décochée, et un
  planning généré qui la reçoit ainsi est à revoir ; un planning en préparation la reçoit cochée. Un planning
  créé ensuite prend la case du planning de saison. La case et son intensité se règlent planning par
  planning, sans toucher les autres. Supprimer une passerelle met à revoir les plannings générés où elle
  était cochée ; un planning jamais généré n'est jamais à revoir. Les matchs, eux, lisent toutes les
  passerelles de la structure, telles qu'elles sont à l'instant.

  Scénario: Une passerelle créée dans la structure arrive décochée dans les plannings validés, cochée dans ceux en préparation, et les plannings générés qui la reçoivent sont à revoir
    Étant donné un petit club dont le planning de saison est généré sans être validé
    Quand je crée la passerelle « SM1 ↔ SF1 » dans la structure
    Alors sa case est cochée dans le planning de saison
    Quand je valide le planning de saison
    Et je prépare les vacances de la Toussaint et les valide
    Et les vacances de février préparées avec une version
    Et je crée la passerelle « U17M1 ↔ U17F1 » dans la structure
    Alors sa case est décochée dans le planning de saison
    Et sa case est décochée dans les vacances de la Toussaint
    Et sa case est cochée dans les vacances de février
    Et les vacances de la Toussaint et les vacances de février sont à revoir
    Et le planning de saison est à revoir
    Quand je prépare les vacances de Pâques
    Alors sa case est décochée dans les vacances de Pâques
    Et créer une passerelle en nommant les vacances de février m'est refusé (422), et rien n'est créé
    Et les vacances de Pâques ne sont pas à revoir
    Quand je supprime la passerelle « U17M1 ↔ U17F1 », décochée dans les vacances de Pâques
    Alors les vacances de Pâques ne sont pas à revoir
    Quand je supprime la passerelle « SM1 ↔ SF1 », cochée dans les vacances de Pâques
    Alors les vacances de Pâques, jamais générées, ne sont pas à revoir

  Scénario: Décocher une passerelle ou changer son intensité dans un planning ne change que la demande de ce planning
    Les quatre équipes sont des rangs S et A, les seules qui reprennent par défaut aux vacances.
    Étant donné un petit club dont le planning de saison est validé avec les passerelles « SM1 ↔ SF1 » et « U20M1 ↔ U17M1 » cochées
    Et les vacances de février préparées avec une version
    Alors après chacun de ces gestes, dans l'ordre, la demande de chaque planning porte « SM1 ↔ SF1 » ainsi, et « U20M1 ↔ U17M1 » toujours
      | geste                                                   | planning de saison | vacances de février |
      | aucun                                                   | préférée           | préférée            |
      | je la décoche dans le planning de saison                | absente            | préférée            |
      | je la passe en obligatoire dans les vacances de février | absente            | obligatoire         |
      | je la recoche dans le planning de saison                | préférée           | obligatoire         |
      | je la décoche dans les vacances de février              | préférée           | absente             |
      | je la recoche dans les vacances de février              | préférée           | obligatoire         |

  Scénario: Planning de saison validé, la demande de placement des matchs suit les passerelles de la structure, et le bandeau ne compte que ce qui touche les entraînements
    Le bandeau du planning de saison compte une passerelle supprimée que la version validée respectait ;
    une passerelle créée, modifiée, ou emportée avec son équipe n'y figure pas.
    Étant donné un petit club dont le planning de saison est validé avec les passerelles « U17F1 ↔ U15F1 » et « U15M1 ↔ U13M1 » cochées
    Et un match à domicile des SM1 à placer samedi
    Alors après chacun de ces gestes, dans l'ordre, la demande de placement des matchs suit la structure, et le bandeau du planning de saison aussi
      | geste                                                                                      | demande                                      | bandeau                       |
      | je crée « U20M1 ↔ SM1 »                                                                     | la porte, de type « pas en même temps »      | ne compte aucune passerelle   |
      | je change le type de « U17F1 ↔ U15F1 » en « à la suite »                                    | la porte, de type « à la suite »             | ne compte aucune passerelle   |
      | je supprime « U17F1 ↔ U15F1 », cochée dans la version validée                               | ne la porte plus                             | compte 1 passerelle           |
      | je supprime « U20M1 ↔ SM1 », créée après la validation                                      | ne la porte plus                             | compte 1 passerelle           |
      | je supprime l'équipe « U15M1 », dont la passerelle était cochée dans la version validée     | ne porte plus « U15M1 ↔ U13M1 »              | compte 1 passerelle           |
