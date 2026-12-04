# Vérification du journal PlantEvent

Exécuter le contrôle depuis un processus CLI de maintenance avec un rôle de
base en lecture seule autorisé à lire les événements de tous les tenants.
Fournir la valeur historique de `AUDIT_CHAIN_SECRET` via le gestionnaire de
secrets. Si PostgreSQL applique
des politiques de visibilité par rôle, vérifier que le rôle du contrôle couvre
effectivement tous les tenants.

```sh
APP_ENV=prod APP_DEBUG=0 php bin/console app:audit:verify-plant-events --no-interaction
```

Programmer un contrôle quotidien dans l’ordonnanceur d’exploitation, hors des
heures de pointe. Configurer une alerte sur un code de sortie non nul, une
exécution manquante ou un dépassement du délai prévu. Conserver la sortie dans
des journaux d’exploitation à accès restreint.

Le résumé compte les chaînes contrôlées, celles qui sont non vérifiables et les
événements dont la signature a pu être vérifiée. Le premier événement en échec
est identifié pour chaque chaîne lorsque son ID est disponible. La commande
quitte avec le code 1 si une chaîne est non vérifiable ou si le filtre tenant
est actif. Le code 0 indique que toutes les chaînes lues ont passé le contrôle,
y compris lorsque le journal est vide.

Le contrôle utilise des lectures successives sans bloquer les ajouts normaux.
Une chaîne créée après le passage de son identifiant ou des événements ajoutés
après la lecture de leur chaîne seront contrôlés lors d’une exécution ultérieure.

## Réponse à une alerte

1. Vérifier l’environnement, la portée du compte de lecture et la version de
   secret attendue. Conserver le résumé et les identifiants en accès restreint.
2. Relancer sur une sauvegarde représentative ou une copie isolée pour qualifier
   le premier événement non vérifiable. Les changements de représentation
   JSONB historiques peuvent produire le même résultat qu’une rupture réelle.
3. Escalader au responsable de l’intégrité du journal. Conserver les lignes
   d’origine et la preuve de l’écart pour l’enquête.

Le contrôle porte sur les événements présents et les champs couverts par le
HMAC en vigueur. Détecter la disparition des derniers événements d’une chaîne
ou d’une chaîne entière exige une preuve externe, encore à définir.
