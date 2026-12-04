# Image immuable et mises à jour — #276

## Construire, tester, publier

Le workflow `Production image` construit une seule image Linux amd64. Les bases
PHP, Composer, Node et les services de test sont référencés par digest SHA-256.
Le check rejette les références flottantes et une différence de version entre
les images PostgreSQL du smoke et de la suite Symfony.

L'image démarre avec son entrypoint de production devant PostgreSQL 16 jetable.
Le smoke vérifie la disponibilité réelle de la base, l'API et les assets Vue.
L'archive conserve le même ID de configuration Docker que l'image testée.

Sur un **push vers main du dépôt officiel uniquement**, un job distinct récupère
l'artefact du même run, vérifie son checksum, sa révision source et son ID,
puis publie cette image sans la reconstruire vers :

```text
ghcr.io/rauzadaj/cultivatrace:sha-<commit>
```

Le tag permet de retrouver une version ; seule la référence `@sha256:...` est
immuable. Le job récupère le digest du manifeste publié, retélécharge cette
référence et compare l'ID à celui de l'image testée. `release.json` contient la
référence immuable, le commit, le checksum, l'ID d'artefact et le lien du run.
Le descripteur est conservé 90 jours, l'archive de test sept jours.
Le digest de manifeste n'est pas l'ID de configuration Docker : ne pas les
interchanger. Aucune publication depuis une PR ou un lancement manuel.

`packages: write` est limité au job de publication ; il utilise le jeton du
workflow. Aucun secret Railway n'est nécessaire. Une première publication peut
nécessiter de vérifier les droits et la visibilité du package GHCR dans GitHub.
La publication distante ne peut être qualifiée qu'après la fusion et son run
sur `main` ; les tests de garde en PR utilisent un registre simulé.

## Promotion vers Railway : étape encore à réaliser

`railway.json` utilise toujours le builder Dockerfile. Cette PR ne change pas
la source du service ni ne déclenche un déploiement. L'exigence « artefact testé
identique à l'artefact déployé » reste ouverte tant que la procédure suivante
n'a pas été exécutée et vérifiée :

1. Attendre tous les checks obligatoires du commit, pas uniquement le smoke.
2. Récupérer `release.json` du run main correspondant et vérifier sa provenance.
3. Configurer le service cible pour utiliser l'image GHCR par **digest**, avec
   l'accès registre nécessaire, au lieu de reconstruire le dépôt.
4. Préparer la migration unique, sauvegarde et retour arrière (#277, #283).
5. Déployer d'abord sur staging ; vérifier image effective, API, parcours métier
   et absence de régression. Consigner le digest effectivement exécuté.
6. Après validation, promouvoir le même digest en production. Conserver le digest
   précédent et vérifier sa compatibilité avec le schéma avant tout rollback.

Figer les bases ne fige pas les paquets `apt-get` à une date donnée. La garantie
visée vient de la promotion de l'artefact testé, pas d'un second build supposé
identique. Ne pas annoncer une validation multiarchitecture : seul amd64 est testé.

## Maintenance et vulnérabilités

Dependabot propose chaque semaine des PR pour Docker, Compose, Composer, npm et
GitHub Actions. Aucun automerge n'est configuré. Voir la
[documentation des écosystèmes](https://docs.github.com/en/code-security/reference/supply-chain-security/supported-ecosystems-and-repositories).
Les références copiées dans le script smoke et les services CI doivent être
actualisées ensemble ; le check de cohérence signale tout oubli.

À chaque alerte `composer audit --locked`, le mainteneur qualifie l'exposition,
consigne l'avis/CVE et les versions concernées, prépare une PR ciblée avec lockfile,
puis exige la CI complète et le smoke. Ne pas ignorer silencieusement une alerte.
Une exception éventuelle doit avoir un responsable, un motif, une mesure de
réduction du risque et une date d'expiration. Une faille exploitable impose de
suspendre la promotion et de préparer une version corrigée.

Les mises à jour de digest suivent le même parcours : revue du changement,
tests, publication de la nouvelle image, validation staging, puis promotion.
L'audit Composer ne couvre pas les paquets système : ne pas présenter cette
procédure comme une certification de l'absence de CVE dans toute l'image.

Le Compose local garde PostgreSQL 13 pour ne pas ouvrir son volume existant avec
un serveur de version majeure différente. Ce service est désormais figé par digest
mais ne représente pas la production PostgreSQL 16. Sa mise à niveau nécessite
une sauvegarde/restauration dans un nouveau volume et une validation séparée.
