# Import standard des lots et transmission CRM

## Format accepté

Les nouveaux imports utilisent le modèle Excel à 14 colonnes validé le 17 septembre 2026 (ou son export CSV). Les en-têtes doivent être sur la première ligne non vide, dans l'ordre A à N avec une colonne O facultative. Les variations d'accents, de casse et de retours à la ligne sont tolérées. Aucun champ métier n'est extrait ou choisi par l'IA.

| Colonne | Destination |
| --- | --- |
| A : référence interne | Référence conservée séparément de l'identifiant Coffrac, sous-titre Global+ et commentaire de création Coffrac |
| B, C : nom, prénom du bénéficiaire | Identité du bénéficiaire |
| D, E, F : adresse, code postal, ville de l'opération | Lieu d'inspection, géocodage Mapbox, lieu d'intervention dans les CRM |
| G, H : téléphone, email du bénéficiaire | Coordonnées du bénéficiaire |
| I : raison sociale du bénéficiaire | Société bénéficiaire et propriétaire du lieu d'inspection Global+, jamais l'installateur |
| J, K, L : adresse, code postal, ville du siège | Adresse du bénéficiaire, distincte du lieu d'inspection |
| M : SIREN du professionnel | Rapprochement de l'installateur dans Coffrac et Global+ |
| N : raison sociale du professionnel | Nom de l'installateur |
| O : Date d'engagement (facultative) | Signature du devis (JJ/MM/AAAA ou date Excel) |

Sans date, la prestation choisie reste celle du lot. Avec une date, les variantes du même code CEE sont comparées par ligne, bornes incluses. Si des variantes datées existent, une seule doit correspondre. En cas de chevauchement ou de période non couverte, l'import signale la ligne à corriger.

Le délégataire reste choisi dans TechCalendar à la création du lot. Pour Global+, le client est proposé uniquement si son nom correspond exactement au délégataire (ou à sa raison sociale Coffrac), après normalisation des accents et de la casse. Les correspondances ambiguës restent à sélectionner. Sans correspondance, le choix manuel requiert une confirmation explicite. Le bénéficiaire et l'installateur ne servent jamais à choisir le client. Le bloc client transmet l'identifiant d'adresse et les coordonnées du client Global+ choisi, sans les remplacer par celles du bénéficiaire.

## Adresses et contrôles

Les espaces, tabulations et retours à la ligne, y compris les espaces insécables issus d'Excel, sont supprimés dans les codes postaux de l'inspection et du siège avant validation et géocodage, à l'import comme lors de la correction d'une ligne de l'aperçu. Les zéros initiaux sont conservés ; à l'import du fichier, un code numérique court reste complété à cinq chiffres comme auparavant. Les valeurs contenant des lettres, de la ponctuation ou plus de cinq chiffres restent signalées, sans troncature ni correction arbitraire. Le fichier original et ses valeurs brutes restent inchangés.

Le nettoyage local retire les suffixes cadastraux, notamment `12 RUE EXEMPLE-000 AB 0152`. Si OpenAI est configuré, seules les adresses dédupliquées lui sont envoyées, sans identité, SIREN ni référence interne. Les réponses incomplètes ou modifiant le lieu sont rejetées. En cas d'indisponibilité, les adresses du fichier nettoyées localement sont conservées.

Mapbox géocode le lieu d'inspection, pas le siège social. Les lignes non géocodées restent dans l'aperçu avec un avertissement. Les avertissements doivent être corrigés ou les lignes décochées avant confirmation. Le fichier original et les valeurs brutes restent disponibles pour le diagnostic.

Dans **Modifier** sur une ligne de l'aperçu après import, le gestionnaire peut désormais choisir :

- **Géocoder l'adresse précise** : comportement habituel, sans validation implicite des avertissements.
- **Utiliser le centre de la commune** : vérification du couple code postal/ville dans le référentiel des communes, sans modifier la voie saisie. Une commune ambiguë ou indisponible ne donne aucune position arbitraire.
- **Conserver l'adresse sans GPS** : choix explicite sans appel de géocodage, avec adresse, code postal et ville obligatoires. Aucune coordonnée fictive n'est créée.

Les replis sont tracés avec l'auteur, la date et l'empreinte de l'adresse validée. Leur avertissement reste visible sans bloquer la création du lot ; les autres avertissements métier restent bloquants. Une modification ultérieure de l'adresse invalide cet accord. Les RDV concernés restent « À vérifier ». En V2, le placement sans GPS reste manuel, sans suggestion automatique, avec les contrôles de secteur, d'habilitation, de disponibilité et la confirmation de vérification du trajet existants. La précision « centre de commune » ou « non localisée » suit le RDV placé. Le résumé de placement affiche séparément le code postal et la ville.

Les imports libres de l'ancien format sont désormais refusés avec l'indication de la colonne attendue. Les lots existants ne sont pas remappés et les aperçus déjà terminés restent confirmables.

## Coffrac

Le POST de création transmet le nom du lot (`lot_name`, enregistré dans `numero_lot`), la référence interne, les deux adresses, le bénéficiaire, l'email et l'installateur/SIREN. Coffrac ajoute la référence interne au commentaire de création. Le rapprochement par SIREN prend priorité sur le nom ; plusieurs entreprises avec le même SIREN provoquent une erreur explicite plutôt qu'un choix arbitraire.

## Global+

À la création, le titre reste « Référence Interne » et le sous-titre reprend normalement la référence métier du dossier. Pour les luminaires RES-EC-104 (01/01/25, 2025 ou fiche sans date, hors SAV), le CRM privilégie le « Numéro Client » de la première page d'une unique facture PDF texte (15 Mio maximum). Nommez la pièce « Facture » et rattachez-la à la ligne du lot ou à la prestation concernée. Une pièce commune au dossier n'est retenue que si celui-ci ne contient qu'une seule prestation. Si la lecture est impossible ou ambiguë, le formulaire le signale et conserve la référence habituelle. La colonne A et les dossiers déjà envoyés ne sont pas modifiés. La lecture locale ne coche pas « Joindre les documents ».

Sur le serveur web et les workers Global+, prévoir les paquets Ubuntu `poppler-utils` (`/usr/bin/pdftotext`) et `util-linux` (`/usr/bin/prlimit`), exécutables par le compte applicatif, avec `proc_open` disponible. Si nécessaire, définir `GLOBAL_PLUS_PDFTOTEXT` avec le chemin absolu du binaire avant la reconstruction du cache de configuration. Sans ces prérequis, le CRM utilise la référence habituelle.

Depuis la directive du 27 novembre 2026, les destinations Global+ des colonnes B et I sont échangées : `lieuInspection.nom` et `raisonSociale` reçoivent B, et `beneficiaire.nom` et `raisonSociale` reçoivent I. Le prénom C reste dans le bloc bénéficiaire ; le bâtiment et les deux adresses ne changent pas. Une valeur absente n'est jamais remplacée par le nom du site ou par l'autre colonne. Ce changement concerne les nouveaux envois, sans modifier les dossiers déjà créés dans Global+ ni les colonnes conservées dans TechCalendar.

La civilité transmise est `M.` (avec le point), valeur exacte du bouton radio dans l'interface Global+ test consultée le 17 septembre 2026 (`/js/7235.091bf3b2.js`, composant client). Le défaut `Mr` indiqué dans Swagger ne correspond pas à ce bouton. Pour les nouvelles créations, le **titre** est le libellé fixe `Référence Interne` et le **sous-titre** contient la référence interne du dossier. Le nom du lot n'est pas transmis tant que le champ API correspondant à **Dossier** n'est pas confirmé. Les suggestions de prestations utilisent les codes des fiches et refusent les correspondances ambiguës ou une autre fiche. Le client est prérempli seulement si le délégataire correspond de manière unique.

Le DTO de création `POST /api/Demande` ne contient pas de champ `idControleur`. L'affectation du technicien s'effectue donc dans la même action utilisateur, par les appels suivants :

1. Créer la demande et enregistrer immédiatement son identifiant dans TechCalendar.
2. Un second job différé lit directement `GET /api/Intervention/ByDemande/{idDemande}`, route fournie par Global+ et confirmée dans Swagger le 23 septembre 2026. L'identifiant dans l'URL est celui du dossier créé (exemple : `5655`), pas celui du RDV TechCalendar. Les anciennes lectures `GET /api/Demande/{id}` et `ListInterventions` ne sont plus utilisées pour la résolution : la première renvoyait une relation vide, la seconde était refusée avec HTTP 403.
3. Retenir l'unique intervention retournée par `ByDemande`. Cette route est limitée au dossier demandé et peut ne renvoyer que `{id}` : elle suffit pour identifier l'intervention, sans dépendre de `GET /api/Intervention/{id}`, refusé avec HTTP 403. Un `idDemande` explicitement différent, plusieurs candidats ou un identifiant différent de celui déjà enregistré restent bloquants. Envoyer ensuite un JSON Patch vers `PATCH /api/Intervention/Patch/{id}` pour `/idControleur`, `/dateIntervention` et `/dateInterventionEnd`.
4. Relire `ByDemande` et vérifier les champs d'affectation disponibles. Si le technicien et les deux horaires sont présents et conformes, l'affectation est confirmée. Si la réponse ne contient pas ces champs, conserver `appointment_sent` : « Affectation envoyée, non vérifiée », sans faux succès ni répétition inutile du PATCH. Une valeur explicitement différente, y compris `null`, déclenche les reprises prévues. Une synchronisation des documents ne masque pas cet état.

Les champs du PATCH proviennent du Swagger de l'environnement de test consulté le 17 septembre 2026 : https://cee-api.test.globalplus.fr/swagger/v1/swagger.json. La route `ByDemande` a été ajoutée par Global+ et son accès confirmé par les retours de production du 23 septembre. **Attention : présence dans Swagger ne signifie pas autorisation pour la clé d'intégration.** Un HTTP 403 sur `ByDemande` ou le PATCH reste une erreur de droits à faire corriger par Global+, pas un délai à contourner par des tentatives répétées. Ne jamais utiliser l'identifiant de demande comme identifiant d'intervention.

En cas d'échec de l'affectation ou de vérification non conforme après les reprises automatiques, l'état local est `appointment_failed`, un avertissement apparaît et le bouton permet de reprendre l'affectation sans recréer le dossier. Une synchronisation des documents ne masque pas cet état. Une réponse valide mais insuffisante pour vérifier les champs après un PATCH accepté utilise l'état distinct `appointment_sent`. Les appels de création concurrents sont verrouillés.

Le message et les logs indiquent l'étape (`resolve_intervention`, `assign_technician`, `verify_assignment`), la méthode, la route et le statut HTTP, sans jeton ni contenu des documents. Le diagnostic est conservé dans `global_plus_payload.appointment_assignment`. Un PATCH accepté suivi d'un refus de lecture est distingué d'une affectation jamais envoyée. Une reprise réutilise l'identifiant d'intervention déjà obtenu et le technicien choisi. Elle ne modifie pas le client d'un dossier existant : aucune route de modification du client n'est fournie dans le contrat actuel ; corriger les anciens dossiers directement dans Global+.

Lors d'une reprise, l'installateur et ses coordonnées sont restaurés depuis `global_plus_payload.last_request.entreprise`, y compris en saisie manuelle ou si l'entrée a disparu du référentiel. Ils restent en lecture seule, car seul le technicien et les horaires sont renvoyés. La liste d'installateurs est regroupée avec leurs coordonnées dans la colonne de droite du formulaire de confirmation.

### Fiche erronée après création

La version du formulaire est choisie à la création. Le connecteur ne dispose pas d'une modification confirmée de cette fiche sur une demande existante. Modifier la correspondance de prestation dans le CRM ne corrige donc pas les demandes déjà envoyées.

Conserver l'identifiant de la demande existante et le verrou anti-doublon. Demander à Global+ s'il peut corriger la fiche sur place, avec conservation du numéro, du RDV et des pièces, et si cette opération est autorisée pour le compte d'intégration. Si le remplacement sur place est impossible, faire confirmer par Global+ le traitement de l'ancienne demande avant d'envisager une nouvelle création. Ne pas effacer l'identifiant dans le CRM ni rejouer le POST pour contourner le blocage.

### Diagnostic de l'affectation

Les traces dédiées sont écrites dans `storage/logs/global-plus-YYYY-MM-DD.log`, avec rotation sur 14 jours et niveau `info` indépendant de `LOG_LEVEL`. Elles contiennent l'identifiant d'opération, le dossier, le numéro de tentative, les routes/statuts HTTP, le nombre de candidats et la raison de leur exclusion. Aucun corps de requête/réponse, clé, adresse, email ou document n'est journalisé. Le détail de l'étape reste également en base, même si le journal Laravel principal filtre les avertissements ou utilise un autre canal.

Une liste vide déclenche les tentatives espacées prévues. Une ambiguïté, un mauvais rattachement ou un 403 arrête le traitement sans PATCH. Après épuisement des tentatives, le message indique explicitement l'arrêt et l'identifiant de diagnostic ; le dossier existant n'est pas recréé. La résolution via la nouvelle route est identifiée par `resolution_source=intervention_by_demande`. Aucun repli vers l'ancienne route refusée n'est effectué.

Après déploiement de ces diagnostics :

```sh
php artisan config:cache
php artisan queue:restart
```

Relancer **Réessayer l'affectation du technicien**, puis lire le journal :

```sh
tail -n 100 -f storage/logs/global-plus-$(date +%F).log
```

Si aucun fichier n'est créé après l'essai, vérifier le redémarrage effectif du worker, les permissions de `storage/logs` pour son utilisateur et son journal système. Le `LOG_CHANNEL` du worker peut différer du processus web tant qu'il n'a pas été redémarré.

## Lots et base CRM V2

Les lots 100 % contrôle sur site créent une fiche CRM locale par ligne confirmée, même avant planification. Les lots échantillonnés ou hybrides n'y projettent que leurs lignes physiquement planifiées ; les contacts non planifiés restent dans le lot. Un lien indexé vers la prestation CRM et les références source uniques évitent une seconde création lors du placement. Les lignes 100 % non encore placées restent dans la file « RDV lots », sans doublon dans la file Cofrac. Un rappel arrivé à échéance sur une ligne déjà planifiée redevient disponible dans la file de prise de RDV.

Le bouton **Modifier / renommer le lot** met à jour son nom et la référence de ses fiches liées sans recréer les lignes. Les détails physiques et contact proposent **Modifier** à côté de **Fermer**, avec relecture des valeurs actuelles et contrôle de concurrence. Les horaires, techniciens et preuves des visites ne sont pas écrasés par cette modification ; les déplacements utilisent le replacement rapide ou le planning existants.

Le suivi des lignes conserve les commentaires internes avec auteur, date et rappel dans `lot_appointment_activities`, y compris pour les contacts sans fiche CRM. Le détail présente les 100 derniers commentaires. Quand une fiche CRM est liée, les notes y sont également conservées. Les changements d'état réutilisent le workflow CRM ; **Problème rendez-vous** avec date et heure arme le rappel automatique existant. Une simple note avec date est une consigne de suivi, pas un changement implicite de statut. Les lots archivés et dossiers supprimés restent en lecture seule. Aucun email, SMS ou envoi Global+ n'est déclenché par la reprise des liens historiques.

La migration du 27 novembre ajoute le journal et son lien indexé vers la prestation. Après déploiement, `lots:sync-dossiers` audite les anciens liens par défaut ; `--apply` complète uniquement les liens/fiches manquants. Le lanceur serveur `tools/deploy/sync-production-lot-dossiers.sh --audit|--apply REVISION` parcourt les lots par lots techniques de 500 lignes, sous les verrous de déploiement et avec un diagnostic privé. Il ne réactive pas les dossiers supprimés, ne change pas les horaires et ne réécrit aucun dossier Global+ existant.

## Déploiement

Déployer les modifications dans **TechCalendar et Coffrac**. Dans TechCalendar :

```sh
php artisan migrate --force
npm ci --ignore-scripts
npm run build
php artisan optimize:clear
php artisan queue:restart
```

Vérifier que le gestionnaire de services relance bien les workers après `queue:restart`. Dans Coffrac, vider les caches applicatifs après déploiement. Aucun nouveau secret n'est nécessaire.

Les tests automatisés simulent les réponses CRM et vérifient les payloads et les reprises. Ils ne remplacent pas une recette sur l'environnement de test Global+ avec son jeton, ses habilitations et un dossier réel.
