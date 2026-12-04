# Contrôles de livraison — issue #257

## Protection de main

Configuration appliquée le 4 décembre 2026 : PR obligatoire, branche à jour,
conversations résolues, suppression et force-push interdits, règles applicables
aux administrateurs. Aucun second approbateur n'est imposé pour ce dépôt individuel.

Checks GitHub Actions obligatoires :

- `build (8.4.1)` et `build (8.4)` : Composer, audit et analyse P0 ;
- `symfony-tests` : PHPStan, tests rapides, migrations et intégration PostgreSQL ;
- `frontend-unit` : typage, tests unitaires et build ;
- `playwright-smoke` : parcours navigateur ;
- `Scan Git history` : recherche de secrets dans l'historique ;
- `Production image smoke` : construction du target `prod`, démarrage réel,
  API prête et fichiers frontend accessibles.

La configuration GitHub est distincte du code. Pour vérifier son état effectif :

```sh
gh api repos/rauzadaj/cultivaTrace/branches/main/protection
gh api repos/rauzadaj/cultivaTrace/rules/branches/main
```

## Schéma PostgreSQL

`composer test:postgresql` crée des bases jetables sur PostgreSQL 16 et applique
les migrations réelles. Après la migration de la base vide, il exécute
`doctrine:schema:validate` sans ignorer la synchronisation du schéma.
Une divergence ou un mapping invalide fait échouer le contrôle obligatoire.
Ne jamais corriger ce contrôle en exécutant `schema:update --force` en CI.

Les tables SQL `sensor_reading` et `effect_outbox` restent exclues du schéma ORM
par la configuration existante. Les tests PostgreSQL spécifiques restent requis
pour leurs invariants et les triggers append-only.

L'activation du contrôle a révélé quatorze différences dans le schéma historique.
Les métadonnées déclarent désormais explicitement les colonnes JSONB déjà migrées,
l'index partiel des fermes archivées et les defaults du registre Health Canada.
La migration `Version20261204000100` aligne uniquement l'identifiant de ce registre
de `SERIAL` vers `IDENTITY`, en conservant les lignes et le compteur de séquence.
Elle prend un verrou exclusif sur le registre pendant sa transaction ; prévoir
ce verrou dans le job de migration. Le calcul du prochain ID tient compte des
numéros déjà alloués, même si leurs lignes ont été supprimées.

## Limites de la preuve

Le workflow image conserve pendant sept jours une archive de l'image testée,
son identifiant Docker, son checksum et la révision source. Le smoke injecte
des clés éphémères à l'exécution ; elles ne sont pas incluses dans cet artefact.

La protection de branche ne prouve pas à elle seule chaque scénario de panne.
La qualification doit injecter des régressions dans une PR de test non fusionnée,
constater l'échec des checks obligatoires et le blocage de la fusion, puis retirer
les régressions. Conserver les liens des exécutions comme preuves.

Qualification du 4 décembre 2026 dans la PR temporaire
[#311](https://github.com/rauzadaj/cultivaTrace/pull/311), non fusionnée :

| Régression volontaire | Preuve d'échec |
| --- | --- |
| Assertion PHPUnit | [Symfony](https://github.com/rauzadaj/cultivaTrace/actions/runs/47347652303) |
| Assertion Vitest | [Frontend](https://github.com/rauzadaj/cultivaTrace/actions/runs/47347652181) |
| Construction Docker (`RUN false`) | [Image](https://github.com/rauzadaj/cultivaTrace/actions/runs/47347652254) |
| Migration levant une exception | [PostgreSQL](https://github.com/rauzadaj/cultivaTrace/actions/runs/47348013643) |

Pour le commit `1bcc0ea`, GitHub renvoyait `isDraft=false` et
`mergeStateStatus=BLOCKED`. Les erreurs volontaires ne font pas partie de la PR
d'implémentation. Le premier smoke positif de l'image est consultable
[ici](https://github.com/rauzadaj/cultivaTrace/actions/runs/47347175774).
Le commit `31f3ef6` a ensuite retiré les trois premières erreurs et injecté
uniquement l'échec de migration ; le gate PostgreSQL a échoué et la PR est restée
`BLOCKED`. La PR de qualification a été fermée sans fusion.

Railway reconstruit actuellement l'image depuis le dépôt. Tester une image en CI
ne garantit donc pas encore que Railway déploie exactement cet artefact.
La promotion d'un artefact immuable et le pinning sont à finaliser dans #276.
Le script `docker-entrypoint.sh` utilisé par cette image lance encore les
migrations au démarrage en production : le job de migration unique relève de
#283. Ne pas confondre ce script avec `docker/app/entrypoint.sh`.
