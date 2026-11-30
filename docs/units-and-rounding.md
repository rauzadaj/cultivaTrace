# Poids et précision — état de l'issue #272

Le flux legacy de récolte stocke les poids brut et net en grammes dans
`harvest_record` en `NUMERIC(10,2)`. Les calculs techniques de ce flux utilisent
des centièmes de gramme entiers : validation des bornes, comparaison brut/net,
ratio net/brut et somme du PDF interne. Le ratio conserve son format existant en
pourcentage à une décimale, arrondi arithmétiquement à la moitié supérieure.
Les événements `PlantEvent` historiques ne sont pas recalculés.
L'API de récolte exige des chaînes décimales pour les poids (les entiers restent
acceptés) ; un nombre JSON flottant est refusé, car son décodage peut masquer
des décimales avant la validation.

Le convertisseur CTLS de la surface déclarée accepte une chaîne décimale avec
au plus deux chiffres après le point et produit exactement deux chiffres.
Les nombres flottants sont refusés, car leur décodage peut perdre la précision
de la valeur reçue avant la validation.
Une précision supplémentaire est rejetée, car son arrondi réglementaire n'est
pas validé. Ce convertisseur ne transforme pas les poids de récolte en quantités
CTLS : la correspondance des classes et unités reste à qualifier.

Avant de considérer #272 terminée pour la production, faire valider par l'expert
métier les unités et précisions de chaque champ réglementaire, les conversions,
le mode et le moment de l'arrondi, et les exemples de référence attendus par
Health Canada. Vérifier ensuite les conversions et exports sur PostgreSQL 16
avec ces jeux de référence. Voir `AUDIT_QUESTIONS.md` (CANADA-01).
