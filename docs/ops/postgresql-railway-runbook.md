# Runbook PostgreSQL Railway

Ce document fixe la stratégie minimale de production pour CultivaTrace sur Railway.

## 1. Connexions

- `DATABASE_URL`
  Doit pointer vers l'endpoint PostgreSQL poolé Railway pour le trafic applicatif HTTP.
- `DATABASE_URL_DIRECT`
  Doit pointer vers l'endpoint PostgreSQL direct Railway pour les opérations longues ou sensibles :
  - migrations Doctrine
  - `doctrine:schema:validate`
  - restaurations
  - imports/exports administratifs

Principe :

- l'application web et les workers utilisent le pooler pour limiter le nombre de connexions ouvertes ;
- les commandes d'administration utilisent la connexion directe pour éviter les timeouts de transaction ou les limitations du pooler.

## 2. Variables attendues

- `DATABASE_URL`
- `DATABASE_URL_DIRECT`

Exemple de convention :

```text
DATABASE_URL=postgresql://USER:PASSWORD@POOLER_HOST:PORT/DB_NAME?serverVersion=16&charset=utf8
DATABASE_URL_DIRECT=postgresql://USER:PASSWORD@PRIMARY_HOST:PORT/DB_NAME?serverVersion=16&charset=utf8
```

Ne jamais commiter ces DSN.

## 3. Usage applicatif

- runtime web :
  - Symfony boot avec `DATABASE_URL`
- opérations manuelles :
  - exporter `DATABASE_URL="$DATABASE_URL_DIRECT"` avant `php bin/console doctrine:migrations:migrate`
  - exporter `DATABASE_URL="$DATABASE_URL_DIRECT"` avant `php bin/console doctrine:schema:validate`

Exemple Railway SSH :

```bash
export DATABASE_URL="$DATABASE_URL_DIRECT"
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console doctrine:schema:validate
```

## 4. Politique de sauvegarde

- backups automatiques Railway activés au minimum en quotidien
- au moins un test de restauration sur staging avant tout go-live
- conserver une fenêtre de restauration compatible avec le support client beta
- déclencher et vérifier un backup récent avant chaque lot de migrations en production

## 5. Déploiement des migrations

1. Vérifier que le commit a passé `composer test:postgresql` dans la CI. Cette commande migre une base PostgreSQL 16 vide jusqu'au dernier schéma, puis recrée cette base au schéma précédent et la migre avec des données représentatives.
2. Vérifier la sauvegarde récente et la disponibilité d'une fenêtre de maintenance. Les migrations sont exécutées via `DATABASE_URL_DIRECT`.
3. Lancer `php bin/console doctrine:migrations:migrate --no-interaction` une seule fois depuis le processus de déploiement.
4. Vérifier `php bin/console doctrine:migrations:status`, `php bin/console doctrine:schema:validate` et les contrôles fonctionnels de santé avant de remettre le trafic.

Ne pas lancer `doctrine:migrations:execute --down` ni `doctrine:migrations:sync-metadata-storage` comme procédure de retour arrière en production. Les migrations de schéma ne sont pas nécessairement réversibles sans perte de données. En cas d'échec, garder le trafic applicatif en maintenance, conserver les logs et l'état de la base, puis corriger avec une nouvelle migration vers l'avant. Si la base est inutilisable, restaurer le backup vers une base distincte, valider le schéma et les données, puis basculer vers cette base après validation.

## 6. Procédure de restauration

1. Identifier l'instant de restauration cible dans Railway.
2. Restaurer vers une base de staging, jamais directement sur la prod au premier essai.
3. Pointer un environnement de validation sur cette base restaurée.
4. Vérifier :
   - `php bin/console doctrine:migrations:status`
   - `php bin/console doctrine:schema:validate`
   - `GET /api/health`
   - login JWT
   - lecture d'un tenant réel de test
5. Seulement après validation fonctionnelle, planifier la restauration prod.

## 7. Vérifications post-restauration

- les triggers append-only existent toujours sur `plant_event` et `journal_entry`
- le dernier lot de migrations est marqué comme exécuté
- aucune variable sensible n'a été écrasée côté Railway
- les workers / cron jobs utilisent bien la base restaurée attendue

## 7. Qualification et reprise des migrations

Avant chaque déploiement qui comporte une migration, relever la version du schéma
sur la base cible et restaurer une sauvegarde récente dans un environnement de
staging isolé. Y exécuter **le même artefact applicatif** et les migrations sur
la connexion directe. Vérifier le nombre de lignes et les relations de chaque
table métier concernée, les colonnes `tenant_id` obligatoires et les triggers
append-only après migration. Le job CI PostgreSQL couvre les scénarios jetables
de base neuve et de montée de version ; il ne remplace pas cette répétition avec
les données réelles restaurées.

Geler les écritures applicatives et les workers pendant l'opération de
production. Vérifier que la sauvegarde de retour arrière est récupérable avant
de lancer `doctrine:migrations:migrate` via `DATABASE_URL_DIRECT`. Conserver la
sortie de commande, la version Doctrine avant/après et l'identifiant de
déploiement dans le journal d'exploitation.

Si la migration échoue, **ne pas relancer à l'aveugle** et ne pas modifier la
table `doctrine_migration_versions` pour faire paraître le schéma à jour.
Maintenir les écritures arrêtées, inspecter l'état du schéma et les triggers,
puis décider entre une correction testée sur copie et la restauration de la
sauvegarde vers un nouvel environnement. Ne rouvrir le trafic qu'après
`doctrine:migrations:status`, `doctrine:schema:validate`, les contrôles tenant
et les parcours de lecture/écriture critiques. Une migration qui rencontre
des lignes `crop` ou `journal_entry` sans tenant doit échouer ; le rattachement
ou la suppression de ces lignes exige une décision humaine documentée (voir
`AUDIT_QUESTIONS.md`).
