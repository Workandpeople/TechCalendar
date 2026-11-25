# Preparation de la production V2 sur le serveur Coffrac

## Cible

- Serveur : `ubuntu@46.105.110.76`, hostname `ns365601`.
- URL temporaire confirmee : `https://cofrac2.geniuscontrole.com`.
- URL finale : `https://cofrac.geniuscontrole.com`.
- Coffrac actuel : `/home/ubuntu/www/coffrac_preprod`, toujours en service.
- Consigne initiale : ne modifier ni les fichiers, ni la base, ni les vhosts,
  ni les regles d'acces de Coffrac original. Exception confirmee le 25 octobre :
  mise en maintenance immediate des seuls vhosts de `cofrac.geniuscontrole.com`,
  avec page statique vers Cofrac 2 et sauvegarde de retour arriere (section 14).
  Le code, les donnees, les documents et les processus originaux restent intacts.
- Ne redemarrer aucun service existant. L'ajout du seul vhost `cofrac2` et du
  certificat a ete demande separement le 23 octobre : il autorise le rechargement
  gracieux d'Apache partage, apres controle de configuration, sans modifier les
  vhosts existants. L'application V2 reste fermee pendant la reprise des donnees.
- Preparer une installation V2 distincte : repertoire, identite de service,
  pool PHP-FPM, base, compte SQL, worker et Reverb propres.
- La reprise finale utilisera des donnees Coffrac actualisees. Le snapshot et
  les comptes de test de la demonstration ne constituent pas la base de production.

## Perimetre de reprise confirme, 23 octobre 2026

Cette section remplace le projet initial de lecture des documents en place.
Ne pas lancer d'import ni de copie partielle avant adaptation et validation du
pipeline de production sur ce perimetre.

- La source metier est la base Coffrac complete et actualisee : tous les
  dossiers, toutes leurs fiches/prestations et tous les statuts, y compris
  factures, annules, archives ou incomplets. Reprendre les RDV passes/presents/
  futurs, commentaires, documents, rapports, controles, marquages de facturation,
  affectations, liens clients/delegataires/installateurs et historiques.
- Tous les types d'utilisateurs Coffrac entrent dans la reprise : internes,
  techniciens, clients, delegataires et autres profils existants. Conserver les
  comptes inactifs/archives comme tels. Traduire les droits dans la V2 sans
  elevation automatique et sans fusionner les homonymes ou emails ambigus.
- Le seul compte issu d'un seeder sera le super-administrateur V2. Ne charger
  aucun seeder de demo/simulation, utilisateurs fictifs, rendez-vous exemples ou
  snapshot de references TechCalendar a la place des referentiels Coffrac.
  Les referentiels techniques initialises par les migrations ne sont pas des
  donnees metier de demonstration ; les rapprocher du referentiel source.
- Les hashes de mots de passe compatibles pourront etre conserves apres
  verification du format. Les comptes incompatibles ou incomplets doivent
  ressortir dans le rapport et suivre un parcours de reinitialisation explicite,
  sans remplacement silencieux par des mots de passe aleatoires.
- Toute table ou colonne non projetee nativement doit etre identifiee dans le
  rapport de couverture et conservee dans la sauvegarde source. Le dump complet
  ne prouve pas a lui seul que l'import natif est complet. Verifier effectifs,
  correspondances stables par identifiants source, liens, droits, audiences,
  etats et blocages historiques de double facturation avant ouverture.
- Les anciennes sessions, jetons actifs, caches et files de jobs/SMS/emails
  restent dans la sauvegarde mais ne sont pas reactives : pas de session heritee
  ni d'envoi rejoue. Les identifiants d'integration sont traites separement des
  donnees metier, sans publication ni reutilisation automatique.

### Controle prealable du snapshot SQL

Le controle serveur fourni le 23 octobre confirme la table `clients` en MyISAM
et les 25 autres tables en InnoDB. La preparation conserve ces moteurs tels quels.
Le collecteur refuse ce cas par defaut ; l'option explicite
`--allow-live-myisam-clients` permet uniquement la collecte de preparation de
ce schema mixte connu. Tout autre cas non InnoDB reste refuse.

`--single-transaction` ne garantit pas la coherence des tables MyISAM modifiees
pendant la collecte. Tant que les employes travaillent, un export de preparation
ne doit donc pas etre presente comme une photographie transactionnelle de toute
la base si ce moteur est encore present. La strategie de collecte et le gel des
ecritures a la bascule finale devront etre valides separement ; aucun verrouillage
ou arret de Coffrac n'est autorise par la preparation actuelle.

Controle deja execute sur le serveur, sans lecture des donnees personnelles ni
modification :

```bash
sudo mysql --defaults-file=/etc/mysql/debian.cnf \
    --protocol=socket --connect-timeout=5 --batch \
    --execute="SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
               WHERE TABLE_SCHEMA='fiche_crm' AND TABLE_TYPE='BASE TABLE'
               ORDER BY TABLE_NAME;"

df -h /var/www/cofrac2 /home/ubuntu/www/coffrac_preprod/public/documents
```

Le disque a toujours 335 Go disponibles au moment de ce controle. Ne pas
convertir `clients`, changer de serveur SQL ou ajouter un verrou global pour
effectuer la collecte de preparation.

### Copie documentaire complete et independante

- Dupliquer physiquement toutes les pieces Coffrac dans un stockage prive V2,
  tous statuts compris. Pas de filtre « hors factures », pas de lien symbolique,
  hardlink ou bind mount vers les originaux comme stockage definitif.
- Inventorier `public/documents`, `public/pdf`, `public/media`,
  `public/signature`, `public/lot_dossier` et `storage/app`, en distinguant les
  pieces metier du code/configuration. Les fichiers non references, manquants,
  vides, liens symboliques et formats non reconnus restent signales ; ne rien
  ignorer silencieusement. Le code PHP, les `.htaccess` et `.user.ini` de
  l'ancien site ne sont pas des pieces a reutiliser par la nouvelle application.
- Ne pas utiliser la selection de simulation du 14 octobre ni son manifeste :
  `tools/coffrac/collect-document-manifest.php` exclut les dossiers entierement
  factures et ne correspond donc pas au besoin de production confirme.
- Conserver les metadonnees, proprietaires metier, dates, commentaires, liens
  aux dossiers/fiches et audiences de chaque piece. Une copie sur disque ne
  suffit pas a valider les droits ni le rattachement dans la V2.
- Prevoir une copie directe et reprenable, sans ZIP/tar intermediaire de 217 Go,
  puis verification des contenus par empreintes et rapprochement DB/fichiers.
  Les nouvelles pieces natives restent distinctes de cette archive historique.
- Recontroler l'espace juste avant copie. Dernier releve : 335 Go libres,
  environ 217 Go dans `public/documents`, soit environ 118 Go restants avant les
  autres repertoires, la croissance et les fichiers temporaires. Ce n'est pas
  une garantie de marge suffisante au moment effectif de la copie.
- Les employes continuant a travailler sur Coffrac, refaire un passage
  differentiel et une collecte SQL coherente a la bascule. La copie initiale
  n'est pas une synchronisation definitive entre les deux applications.
- Ne supprimer aucune piece originale pendant les essais. Toute suppression
  future demandera une validation distincte apres recette, verification de
  l'independance de la V2 et d'une sauvegarde restaurable hors de l'ancien site.
  La duplication sur le meme serveur ne remplace pas une sauvegarde externe.

## Inventaire fourni le 23 octobre 2026

Le rapport a ete produit par `tools/deploy/audit-production-host.sh`, sans
bootstrap Laravel, lecture du `.env`, modification de base ou rechargement de service.

| Element | Constat |
| --- | --- |
| OS | Ubuntu 22.04.5 LTS |
| Disque racine | ext4 sur RAID1, 1.8 To, 335 Go disponibles, 81 % utilises |
| Inodes | 2 % utilises |
| Memoire | 62 Gio au total, 59 Gio disponibles |
| Charge moyenne | 0.01 / 0.08 / 0.20 |
| Documents Coffrac | 217 Go dans `public/documents` |
| MySQL | 8.0.46, ecoute locale ; `/var/lib/mysql` occupe 1.4 Go toutes bases confondues |
| PHP CLI par defaut | 8.4.27 ; PHP 8.3 et 8.5 sont aussi presents |
| PHP-FPM actifs | 7.3, 7.4, 8.3 ; aucun service 8.4 actif dans le rapport |
| PHP 8.4 CLI | `intl` et `bcmath` absents de la liste des extensions chargees |
| Composer | 2.8.9 |
| Node | 12.22.9 : incompatible avec les engines du Vite verrouille dans le projet |

Le `composer.lock` actuel exige PHP >= 8.4.1. Ne pas modifier les handlers des
sites existants ni la version PHP globale pour installer le pool V2.
Les assets peuvent etre compiles hors serveur ; aucune mise a niveau globale
de Node n'est necessaire si ce mode de livraison est retenu.

L'inventaire SQL par socket root sans mot de passe a ete refuse. Aucune taille
par base ni aucun acces administrateur MySQL n'a ete valide par ce controle.

## Sites charges par Apache

Neuf noms possedent un vhost HTTPS :

- `amo.workandpeople.fr`
- `cofrac.geniuscontrole.com`
- `mar.th-inspection.fr`
- `my-audit.fr`
- `mydim.dajtconsulting.fr`
- `mymar.geniuscontrole.com`
- `old.people-manager.fr`
- `rgeaudit.fr`
- `th-inspection.fr`

`preprod.geniuscontrole.com` possede aussi un vhost HTTP. Le vhost HTTP par
defaut est `ns365601.ip-46-105-110.eu`. Ces configurations chargees ne prouvent
pas que chaque site recoit encore du trafic ou peut etre arrete.

La premiere version du script utilisait `grep -r`, qui ne suivait pas les liens
de `sites-enabled`. Les noms sont confirmes par `apache2ctl -S`, mais les
directives detaillees doivent etre relues. Le script utilise desormais `grep -R`.

## Constat de securite sur l'ancien site, conserve sans remediation

Le fichier `public/universign/css/images/108492/index.php` est toujours present,
avec l'empreinte SHA-256 `ef895e9386a21777b94fce3a05d08a14bea9969be84cc36f5bddc9a1cd9a53c7`.
Elle correspond a la copie analysee le 14 octobre, qui contient un gestionnaire
de fichiers permettant notamment lecture, modification et televersement.
Ce controle constate le contenu connu ; il ne prouve pas son accessibilite HTTP
actuelle, son execution ou l'absence d'autres fichiers parasites.

Les trois `.htaccess` suspects deja releves restent aussi presents dans
`public/pdf/875032`, `public/media/440055` et `public/lot_dossier/533657`, avec
leur empreinte connue `b4cdad551a2258c7b743f0dda5075af1f6e9b10f88cf237bfa7c66b15cc93e5d`.

Ces observations restent documentees. Ne pas visiter ni executer le script
suspect. A la demande de l'utilisateur, ne modifier aucune regle de l'ancien
site : la preparation porte uniquement sur la nouvelle installation V2.

### Complement de configuration recu le 23 octobre

Les trois vhosts Coffrac (HTTP, HTTPS et preprod HTTP) servent bien cette racine
avec `AllowOverride All` et `Require all granted`. Coffrac HTTP/HTTPS utilise
explicitement PHP 8.3 FPM pour les fichiers `.php`. Les `.htaccess` de chacun
des quatre niveaux `universign`, `css`, `images` et `108492` contiennent une
exception `Allow from all` pour `index.php`, apres un refus PHP general.
Aucune regle de confinement de ce chemin n'apparait dans le complement fourni.
L'URL suspecte n'a pas ete appelee ; aucune exploitation n'est confirmee.

PHP 8.4 FPM, intl et bcmath sont non installes et disponibles en version
`8.4.27-1+ubuntu22.04.1+deb.sury.org+1` dans les depots deja configures.
Examiner une simulation d'installation avant modification du serveur partage.

### Proposition de confinement retiree

Les scripts de blocage proposes ont ete retires du workspace apres la consigne
explicite de ne pas modifier Coffrac. L'agent ne les a jamais executes sur le
serveur. Ne pas executer une copie qui aurait ete transferee auparavant.

## Preparation isolee de l'acces GitHub et du clone

`tools/deploy/prepare-production-checkout.sh` cible uniquement le nouveau compte
`cofrac2-deploy`, son home prive et le nouveau repertoire `/var/www/cofrac2`.
Il ne lance ni Apache, ni PHP-FPM, ni Composer, ni Laravel, ni commande SQL.
Il ne lit pas le `.env` de Coffrac et n'accorde pas de droits sur ses documents.

1. Executer `--prepare-ssh` en root sur `ns365601`. Le compte de deploiement
   a un mot de passe verrouille, aucun acces sudo ajoute et une cle sortante
   Ed25519 dediee. Seule la cle publique est affichee.
2. Ajouter cette cle dans les Deploy keys de `Workandpeople/TechCalendar`, en
   lecture seule. La cle d'hote GitHub Ed25519 est epinglee depuis sa documentation
   officielle dans un fichier propre a ce compte, sans modifier les autres acces SSH.
3. Publier les correctifs V2 valides avant le clone. Executer `--clone-v2`
   uniquement lorsque la cle est ajoutee et la revision cible disponible.
   Le script refuse une destination deja presente et conserve une copie
   partielle en cas d'echec, sans lancer l'application.

Le 23 octobre, l'utilisateur confirme l'execution de `--prepare-ssh` sur
`ns365601`, l'ajout de la cle publique comme Deploy key du depot et le clone
de `v2` dans `/var/www/cofrac2`, initialement au commit `18a91efc`.
Aucun service V2 n'est encore demarre.

L'utilisateur PHP de la V2 sera distinct du compte de deploiement et des
processus `www-data` de l'ancien site. Cette separation ne constitue pas une
validation de l'integrite de l'ensemble du serveur.

Verification dans un conteneur Linux ephemere sans reseau : creation et
reeexecution sans regeneration de cle, permissions 0700/0600, refus de lecture
par `www-data`, refus d'un compte non reconnu et absence de modification des
fichiers/configurations Coffrac factices. Un second controle clone un depot
factice via un transport SSH simule, verifie la branche V2, les permissions,
l'absence de `.env` et le refus d'ecraser une destination existante. Aucun appel
GitHub et aucun compte ou fichier cree sur le vrai serveur pendant ces tests.

## Installation des dependances de la nouvelle V2

La simulation fournie par l'utilisateur confirme uniquement trois nouveaux
paquets : `php8.4-fpm`, `php8.4-intl`, `php8.4-bcmath`, en version
`8.4.27-1+ubuntu22.04.1+deb.sury.org+1`, sans mise a niveau ni suppression.
Le paquet FPM exact du PPA a ete telecharge et examine localement, sans execution :
SHA-256 `6593e784c734ad73940d0d69a1d61f26f0736fe672a6b8be5c1d027f7f20c98f`.
Son `postinst` n'active pas la configuration Apache par defaut et passe par
`invoke-rc.d` pour le demarrage du nouveau FPM.

`tools/deploy/install-production-dependencies.sh --install-v2-dependencies` :

- Exige le bon serveur et un checkout V2 propre, appartenant au compte de
  deploiement, sans `.env` et sans PHP 8.4 FPM actif.
- Refuse tout plan APT qui ajoute un autre paquet, supprime un paquet ou met
  a niveau un paquet deja installe ; les trois versions sont epinglees.
- Telecharge avant de bloquer temporairement les actions de service via
  `policy-rc.d`. La politique precedente (y compris un lien symbolique) est
  preservee puis restauree, egalement en cas d'echec ordinaire ou d'interruption
  captee. `needrestart` est suspendu pour cette seule commande APT.
- Compare les configurations Apache actives et les proprietes systemd des
  services existants avant/apres. Aucun demarrage, arret ou rechargement explicite.
- Verifie PHP et ses extensions, puis execute Composer avec PHP 8.4 comme
  `cofrac2-deploy`, sans plugin ni script, avec les versions verrouillees,
  optimisation de l'autoload et audit des dependances installees.
- N'execute ni Artisan, ni generation de cle, ni migration, ni connexion SQL.
  PHP 8.4 FPM reste arrete ; le pool dedie, le `.env` et la base viennent ensuite.

Le diagnostic est prive dans `/var/tmp/cofrac2-dependencies-*`. Le test
`tools/deploy/tests/check-production-dependencies.sh` ne peut fonctionner que
dans un conteneur Docker jetable explicitement marque. Il simule APT/systemd/
Composer sans reseau : restauration de politique absente, reguliere ou symbolique,
echec d'installation, refus d'une mise a niveau inattendue, execution Composer
non-root et conservation des fichiers Coffrac factices.

### Reprise apres installation des paquets

Les trois paquets ont ete installes sur le serveur. Le premier controle a
interrompu la suite avant Composer : seul l'ancien resultat d'execution
`ExecReload` d'Apache est passe d'un rechargement historique a un resultat vide
(`start_time=[n/a]`, `pid=0`). Les PID, demarrages et etats actifs des anciens
services ainsi que les configurations Apache sont restes identiques. Le nouveau
FPM est inactif, et la politique temporaire a ete restauree.

La comparaison accepte desormais uniquement cette remise a zero d'historique,
avec definition de commande et identite de service inchangees. Un nouveau
resultat de rechargement, un changement de PID, de demarrage, de commande ou
d'etat reste bloquant. Les snapshots bruts restent dans le diagnostic prive.

Apres un fast-forward du clone V2, utiliser `--composer-only` pour verifier les
versions exactes des trois paquets deja installes et installer les dependances
verrouillees. Ce mode n'execute aucune commande APT et ne touche pas a
`policy-rc.d`. Il conserve les controles de checkout propre, absence de `.env`,
FPM 8.4 inactif, extensions PHP et isolation des services/configurations, y
compris apres Composer. Les tests simulent la remise a zero observee, refusent
les vrais changements et verifient la reprise sans APT ainsi que le refus
d'une version de paquet differente.

La reprise `--composer-only` a termine sur le serveur : 91 dependances installees,
extensions et plateforme PHP 8.4.27 conformes, aucune alerte connue a l'audit
Composer. Les controles finaux de services et de configurations Apache ont passe.

## Nouvelle base et configuration initiale

Le compte root MySQL sans mot de passe est refuse, mais l'acces existant de
maintenance via `/etc/mysql/debian.cnf` fonctionne. `debian-sys-maint@localhost`
possede les droits de creation et d'attribution necessaires. Aucun changement
d'authentification, second moteur SQL ou redemarrage MySQL n'est necessaire.

`tools/deploy/prepare-production-database.php --create-new-v2-database` s'execute
en root, avec PHP 8.4 sur `ns365601`, sans bootstrap Laravel :

- Exige le bon repertoire, le proprietaire de deploiement, une branche V2
  propre et l'absence de `.env`, de config cachee et d'etat de preparation.
- Utilise le client MySQL et sa configuration de maintenance existante sans
  extraire ni afficher son mot de passe. Verifie le compte, le port et MySQL 8.0.
- Refuse une base `cofrac2production` ou un utilisateur `cofrac2_app` deja present,
  y compris sur un autre host. Le nom de base sans joker ni underscore evite les
  ambiguites de portee des GRANT de base.
- Genere les secrets sur le serveur et les conserve avant tout DDL dans
  `/var/lib/cofrac2-production/initial-production.env`, prive root 0700/0600.
- Cree uniquement cette nouvelle base utf8mb4 et les deux comptes locaux
  `cofrac2_app@localhost` / `cofrac2_app@127.0.0.1`, avec droits sur cette base
  seule, aucun privilege global ni GRANT OPTION.
- Verifie une connexion applicative TCP, la base vide et ses droits, puis
  installe le nouveau `.env` en 0600 pour `cofrac2-deploy`. Le futur runtime
  recevra uniquement les droits necessaires lors de sa preparation distincte.
- Ne lance aucune migration, import, seed, API, notification ou commande de
  service. Le compte de maintenance ne figure jamais dans le `.env` applicatif.

Le modele `tools/deploy/production.env.example` active la V2 native en production,
desactive le debug et configure une session HTTPS propre au nouveau domaine.
Les identifiants API restent vides, les emails sont en log, SMSFactor desactive
et en mode simulation, CAPCEE desactive. Le connecteur Coffrac reste sans URL
ni jeton. Reverb est prepare sur loopback, avec ses nouveaux secrets et une
origine HTTPS dediee ; aucun port n'est ouvert et aucun processus n'est demarre.

Les operations DDL MySQL ne sont pas transactionnelles. En cas d'echec partiel,
les secrets restent dans le dossier prive ; aucune base ni aucun compte n'est
supprime ou reinitialise automatiquement. Examiner l'etape signalee avant
toute reprise, sans publier les fichiers prives. Le fichier `DATABASE-READY.json`
atteste seulement la base vide et le `.env` initial, pas une recette applicative.

Le test `tools/deploy/tests/check-production-database.sh` exige un environnement
Docker jetable explicitement marque. Test reel sur MySQL 8.0.46, sans port publie
ni base utilisateur montee : refus des cibles existantes, droits limites,
interdiction de lecture d'une autre base et de creation d'utilisateurs, secrets
non affiches, refus de regeneration et conservation des fichiers/configurations
Coffrac factices. Un echec DDL force conserve les secrets sans publier de `.env`
invalide ni effacer la base partiellement preparee.

La creation a ete confirmee par l'utilisateur sur le serveur : base
`cofrac2production` vide, connexion TCP du compte limite validee et `.env`
installe en 0600. Aucun import, migration ou service lance a cette etape.

## Runtime et initialisation du schema

`tools/deploy/initialize-production-schema.sh --initialize-empty-v2-schema`
prepare seulement la nouvelle installation :

- Verifie le bon serveur, un checkout V2 propre, les empreintes du `.env` et
  de la preparation privee, et l'absence de configuration cachee. La connexion
  applicative doit encore viser une base V2 completement vide.
- Cree `cofrac2-app`, compte systeme a mot de passe verrouille et shell nologin,
  sans groupe supplementaire. Le marqueur root dans le dossier de preparation
  permet de reconnaitre cette seule identite ; aucun compte inconnu n'est adopte.
- Laisse le code a `cofrac2-deploy`, lisible mais non modifiable par le runtime.
  `.git` reste prive au deploiement. Le `.env` devient root:cofrac2-app 0640,
  lisible par PHP seulement, sans modification de son contenu.
- Rend `storage` et `bootstrap/cache` inscriptibles par le runtime et le
  deploiement. Le seul lien Web pointe vers `storage/app/public` ; les parents
  autorisent uniquement la traversee et les documents prives restent inaccessibles
  a Apache. Aucun lien ni permission n'est ajoute au stockage historique Coffrac.
- Execute `package:discover`, puis `migrate --force` comme `cofrac2-app`, dans un
  environnement CLI nettoye pour que les variables du terminal ne remplacent pas
  le `.env`. Ni `migrate:fresh`, ni seed, ni scheduler, ni worker n'est lance.
- Verifie les migrations appliquees et l'absence d'utilisateurs, dossiers, lots,
  RDV et jobs. Les donnees de reference creees par les migrations (departements,
  expediteur mail sans identifiant SMTP) sont conservees. Aucun compte de demo
  ou admin artificiel n'est cree.

Le journal est prive dans `/var/lib/cofrac2-production/schema-initialization.log`.
`SCHEMA-READY.json` n'est publie qu'apres les controles reussis. En cas de migration
partielle, ne pas relancer automatiquement : la cible non vide sera refusee,
sans suppression ni remise a zero. Un script deja reussi est egalement refuse.
Le compte de maintenance MySQL n'est pas utilise pour ces migrations.

Verification en conteneurs jetables sur MySQL 8.0.46 avec les migrations reelles :
73 migrations, 46 tables, donnees metier vides, refus d'un `.env` modifie et d'une
base non vide. Le test verifie l'ecriture dans le stockage par le runtime,
la lecture seule du code et du `.env`, le refus d'acces au depot Git, aux secrets
de maintenance et aux fichiers prives par Apache, ainsi que la conservation des
fichiers/configurations et de la table Coffrac factices. Aucun port MySQL n'est
publie et aucun service du serveur reel n'est sollicite.

L'utilisateur confirme maintenant la fin de l'initialisation du schema sur le
serveur. L'etape Laravel a ete longue et silencieuse car sa sortie etait
redirigee dans le journal prive ; elle a termine sans import ni changement de
service. Ne pas relancer ce script initial sur la base maintenant structuree.

## Collecte actualisee de Coffrac

`tools/deploy/collect-production-coffrac.sh --export-current-coffrac` collecte
la base source `fiche_crm`, sans bootstrap de l'ancien Laravel :

- Utilise la connexion locale de maintenance existante et verifie les tables
  metier attendues. Refuse les tables de base non InnoDB, sauf la seule table
  `clients` en MyISAM apres acceptation explicite par l'option ci-dessus. Ne
  transforme aucun moteur et n'ajoute aucun verrou explicite.
- Produit un dump complet avec `--single-transaction --quick`, sans purge GTID,
  sans flush global et a priorite reduite. Les lignes InnoDB sont lues dans une
  transaction ; `clients` MyISAM reste une lecture en direct. Inclut donnees,
  structures, vues, triggers, routines et evenements dans la sauvegarde privee.
  Ne pas faire de modification de schema source pendant la collecte. Une lecture
  MyISAM peut retarder des ecritures pendant sa duree ; ne pas promettre une
  absence totale d'impact simplement parce que les verrous explicites sont exclus.
- Ecrit seulement dans un nouveau dossier root 0700 sous
  `/var/lib/cofrac2-production/coffrac-source-*`. Le dump, les erreurs et les
  inventaires restent en 0600 ; aucune information de dossier n'est affichee.
- Conserve un inventaire des tables et colonnes, sans valeurs de lignes ni
  valeurs par defaut. Les volumes et nombres de lignes d'`information_schema`
  sont des estimations, distinctes des comptages exacts du futur import.
- Controle gzip et SHA-256. Un export incomplet reste nomme `.partial`, sans
  manifeste de validation. Un verrou local refuse deux exports simultanes.
  Compare aussi la liste des tables/moteurs avant et apres collecte : un
  changement detecte invalide l'export, sans pretendre detecter tout DDL transitoire.
- Indique les horaires et la limite de coherence dans `collection.txt` :
  `collection_type=online_preparation_snapshot`,
  `data_consistency=mixed_engines_not_atomic`, `non_transactional_tables=clients`
  et `final_cutover_ready=no` pour le schema mixte actuel. Les checksums prouvent
  l'integrite des fichiers produits, pas la coherence globale de la source active.
- Ne restaure aucun SQL, ne modifie aucune ligne source ou V2, ne lance aucun
  service et ne copie aucun document.

Test reel en conteneurs jetables MySQL 8.0.46 : dumps InnoDB et mixte contenant
les objets attendus, integrite gzip/SHA-256, conservation des donnees source et
V2 ainsi que des fichiers/configurations factices. Le journal SQL verifie
l'absence d'ecritures, de `FLUSH` et de `LOCK TABLES` pendant les collectes.
Verification du refus des moteurs inattendus, de MyISAM sans option explicite,
d'un export concurrent, d'un echec force du client et d'un moteur change pendant
la collecte. Ces ALTER de test restent confines aux conteneurs jetables.

Commande de preparation pour le schema confirme :

```bash
sudo -H -u cofrac2-deploy \
    git -C /var/www/cofrac2 pull --ff-only origin v2 &&
sudo bash /var/www/cofrac2/tools/deploy/collect-production-coffrac.sh \
    --export-current-coffrac --allow-live-myisam-clients
```

Cette collecte est un cliche de preparation/recette. Les employes continuant a
travailler sur Coffrac, une nouvelle collecte coherente sera necessaire lors de
la bascule finale ; ce premier dump ne constitue pas une synchronisation live.
Le dump contient des donnees personnelles et des hashes d'authentification : ne
pas le publier ni le recopier dans le repertoire Web ou le home du runtime PHP.

Ne jamais restaurer ce dump brut dans `cofrac2production`, dont le schema est
natif TechCalendar. L'importeur `Simulation\SnapshotImporter` et les seeds de
demo ne conviennent pas a la production : ils remplacent les mots de passe,
ajoutent un administrateur de simulation et n'activent pas tous les comptes
historiques. La reprise de production doit reutiliser les projections metier
sans ces comportements, avec rapprochements et droits explicites, controles
de facturation et de visibilite, puis un rapport avant toute ouverture externe.

## Audit du dump actualise, 23 octobre 2026

Les etapes HTTP, certificat, HTTPS et timer dedie ont ete executees avec succes
sur le serveur. L'acces HTTPS a aussi ete controle depuis le poste local : HTTP
503 avec la page d'attente prevue. L'application V2 n'est pas encore ouverte.
Le certificat emis expire le 21 janvier 2027 ; son renouvellement dedie est actif.

La collecte source est conservee dans
`/var/lib/cofrac2-production/coffrac-source-20261023T175042Z-KiAdur69`.
Le dump compresse fait 36350412 octets, collecte terminee a 17:50:54 UTC.
Sa copie locale a ete verifiee par SHA-256 et gzip, puis restauree en MySQL
8.0.46 jetable, sans reseau, port publie ou fichier hote monte. Le planificateur
SQL, LOCAL INFILE et les exports de fichiers SQL sont desactives dans la copie.
Les estimations du fichier `tables.tsv` ne sont pas les comptages ci-dessous.

### Effectifs exacts constates

| Source | Lignes |
| --- | ---: |
| Utilisateurs | 288 |
| Dossiers | 17624 |
| Fiches de dossiers | 16986 |
| Types de prestations | 57 |
| RDV de dossiers | 16693 |
| RDV externes | 3755 |
| References documentaires de dossiers | 104932 |
| Chemins documentaires distincts, comparaison binaire | 104599 |
| Commentaires | 65739 |
| Historique | 130412 |
| Entreprises/installateurs | 1731 |
| Modeles email / SMS | 14 / 2 |
| Lots Coffrac | 1 |
| Ancienne table `clients` | 0 |

Les comptes clients sont dans `users`, pas dans la table vide `clients`.
Les types source sont : 34 super-admins, 2 referents techniques, 1 agence,
63 techniciens terrain, 177 entreprises/clients/installateurs/partenaires,
1 auditeur et 10 delegataires. Le type 6 est AUDITEURS : ne pas le projeter
comme organisation cliente. Le rapprochement historique V2 a ete corrige pour
ne creer des organisations externes qu'a partir des types 5 et 7.

Decision utilisateur confirmee : les 34 super-admins source deviennent des
gerants V2 (`role=0`, `admin=false`), avec requalification planning possible
ensuite. Seul le compte du seeder obtient l'administration globale. Deux de
ces 34 comptes sont inactifs/archives : ne pas les reactiver. Les quatre
profils atypiques referent/agence/auditeur sont importes desactives, avec leur
historique conserve, sur confirmation utilisateur du 23 octobre. Ne pas les
confondre avec les partenaires ni les activer avant requalification explicite.
Les champs d'autorisation source sont conserves dans le rapport de preparation.

Les 288 hashes sont reconnus comme bcrypt PHP valides en forme, couts 10 ou 12,
sans impression des hashes ni connaissance des mots de passe. Cela permet
d'envisager leur conservation ; cela ne constitue pas un test de connexion.
Il n'y a aucun doublon d'email apres normalisation lower/trim dans cet audit.
Les jetons et demandes de reset source restent exclusivement dans la sauvegarde.

### Ecarts a conserver et traiter explicitement

- 646 dossiers ne possedent aucune fiche source. Leur champ `status_id` de
  dossier vaut 1, ce qui ne suffit pas a inventer une prestation ou un etat de
  fiche. Les conserver sans fabriquer de donnees pour remplir l'interface.
- 1090 lignes de RDV ont une heure ou une affectation technique inexploitable :
  600 sans horaire complet, 499 sans technicien, avec neuf cas communs. Aucun
  lien dossier/fiche n'est orphelin ou incoherent. Trois derniers RDV encore
  rattaches a des etats attente/probleme sont incomplets, tous dans le passe
  au 23 octobre. Ne pas creer d'heure ou de technicien fictif pour les projeter.
- 16 affectations du champ client pointent vers un profil autre que le type 5 :
  15 internes et un delegataire. Garder les references dans le rapport de revue,
  sans creer automatiquement de comptes clients a partir de ces internes.
- 9 commentaires referencent un auteur absent. Conserver le commentaire et son
  identifiant auteur historique, sans generer un utilisateur de remplacement.
- 13096 dossiers possedent un client et un delegataire distincts : il faut
  maintenir les deux affectations et les trois audiences de contenu.
- 12978 dossiers sont actuellement marques factures via leurs fiches, mais
  14177 dossiers possedent une preuve historique de passage au statut 11.
  Les 1199 dossiers sortis de cet etat doivent conserver le blocage de double
  facturation. La table de facturation est vide : ne pas limiter la reprise
  comptable a cette table ni inventer des paiements ou numeros de facture.
- Les 104932 references ne prouvent pas la presence physique des fichiers :
  celle-ci reste a controler sur le serveur pendant la copie complete. Les
  doublons de chemins sont des references partagees, pas des documents a supprimer.

L'outil local `tools/fixtures/audit-production-coffrac.sh` reproduit la restauration
et les controles agreges dans un nouveau dossier prive. Il refuse le serveur
de production, supprime son conteneur et son volume a la fin et ne charge aucun
`.env` ou bootstrap Laravel. Le rapport scelle exige `native_import_ready=false`
et `final_cutover_ready=false` : un audit reussi n'est pas un import valide.
Il exclut les valeurs individuelles et refuse des champs supplementaires comme
les mots de passe. Les tests couvrent aussi l'integrite de la source, les audits
incomplets, les doublons de comptages, les liens symboliques et les ecrasements.

### Repetition de l'import natif, locale uniquement

Les nouveaux outils sont sous `tools/fixtures/production/`. Ils ne fournissent
volontairement aucune commande d'import sur `cofrac2production` : la couverture
metier et la copie documentaire doivent encore etre validees. Ne pas remplacer
leurs controles de cible ni utiliser un seeder de simulation pour contourner cela.

`prepare-dataset.sh` restaure la collecte verifiee dans MySQL 8.0.46 jetable,
sans reseau, port publie ou montage hote. Il extrait les 21 tables metier en
JSONL, controle les comptages exacts et empreintes, et conserve separement les
hashes bcrypt dans `credentials.jsonl`. Aucun `remember_token`, jeton de reset,
jeton API ou job historique n'est projete. Les textes UTF32 des modeles mail
ET SMS sont conserves octet pour octet avec leur charset, pas convertis avec perte.
Le repertoire produit est prive et contient des donnees personnelles : ne jamais
le joindre a un ticket, committer ou placer dans un repertoire public.

`rehearse.sh` utilise un deuxieme MySQL jetable, sans aucun port publie, et un
processus PHP dans le meme reseau ferme. Le code et le dataset sont montes en
lecture seule ; le `.env` local et les caches applicatifs ne sont pas charges.
Le compte SQL n'a de droits que sur `cofrac2_native_rehearsal`. Les migrations
natives sont appliquees et seul `AdminUserSeeder` est execute. Les deux conteneurs
et le volume SQL sont supprimes a la sortie ; le rapport reste dans un nouveau
repertoire prive. Il n'est pas possible de relancer cette commande sur une base
de production, meme avec l'option de repetition activee.

Exemple sur le Mac, avec deux destinations nouvelles a chaque essai :

```bash
bash tools/fixtures/production/prepare-dataset.sh \
    "$HOME/Downloads/coffrac-production-20261023" \
    "$HOME/Downloads/coffrac-production-20261023/dataset-native-NOUVEL-ESSAI"

bash tools/fixtures/production/rehearse.sh \
    "$HOME/Downloads/coffrac-production-20261023/dataset-native-NOUVEL-ESSAI" \
    "$HOME/Downloads/coffrac-production-20261023/repetition-native-NOUVEL-ESSAI"
```

Repetition reelle validee le 23 octobre sur le dump actualise :

| Projection | Effectif verifie |
| --- | ---: |
| Comptes Coffrac, hashes inchanges | 288 |
| Super-admin issu du seul seeder | 1 |
| Organisations clients / delegataires | 187 |
| Dossiers natifs | 17624 |
| Fiches natives | 16986 |
| RDV natifs exploitables, historiques et externes inclus | 19356 |
| Commentaires et historiques natifs | 196151 |
| Lignes metier conservees dans l'archive | 358257 |
| Preuves de facturation par fiche | 14181 |
| Dossiers distincts proteges par ces preuves | 14177 |
| Sessions, jetons ou envois reactives | 0 |

Les dossiers/fiches gardent leurs identifiants source. Les correspondances
des comptes sont dans `coffrac_user_links`, jamais deduites d'un nom ou d'un
email approximatif. Une collision entre l'email du seeder et un compte source
annule l'import, au lieu d'elever ce compte en super-admin. L'import est
transactionnel et un second passage du meme dataset ne cree aucun doublon.
Les projections communes avec la simulation sont extraites dans
`App\Services\Coffrac\CoffracProjector`, sans retirer les garde-fous de simulation.

Les 1090 RDV incomplets restent archives avec leurs identifiants de revue.
Deux autres RDV depassent la longueur native de l'adresse : meme traitement,
sans tronquer silencieusement ni inventer un horaire. Les 646 dossiers sans
fiche restent natifs, sans prestation fictive. Les coordonnees GPS absentes ne
sont pas fabriquees ; aucun geocodage externe n'est appele pendant la reprise.

Le rapport reste explicitement `native_import_ready=false` et
`final_cutover_ready=false`. Points encore bloquants : copie documentaire
complete et empreintes, validation des permissions et categories des portails
externes, qualification des techniciens/durees de prestations, mapping natif
des lots/satisfactions/modeles mail et SMS, et strategie de photographie finale.
Dans cette copie, aucun dossier n'a de `lot_id` et aucune fiche ne renseigne
`is_favorable` : ne pas inventer des rattachements ou une satisfaction a partir
des libelles libres. Les 8 valeurs `avis_satisfaction` de dossier et tous les
champs de rapport restent dans l'archive pour rapprochement explicite.

Les 187 comptes externes sont crees mais `portal_enabled=false`, permissions
et categories explicites vides : l'ancien profil delegataire n'autorise que la
categorie rapport, ce qui n'equivaut pas automatiquement aux nouvelles categories.
Leurs acces seront ouverts apres traduction et controle des droits, pas par
application des valeurs permissives par defaut de la V2.

## Nouveau vhost et certificat HTTPS independants

Le DNS controle depuis le poste de preparation le 23 octobre retourne
`46.105.110.76` pour `cofrac2.geniuscontrole.com`, sans AAAA ni CAA observes.
L'obtention effective du certificat reste a executer sur le serveur ; les tests
locaux n'utilisent ni le serveur reel ni l'autorite publique.

`configure-production-web.sh` ajoute le seul fichier
`/etc/apache2/sites-available/cofrac2.geniuscontrole.com.conf` et son lien actif.
Il exige `--reload-shared-apache`, refuse un domaine deja configure ailleurs,
verifie les modules deja charges sans en activer de nouveaux, puis effectue
`configtest` et un rechargement gracieux du service partage. Il compare les
autres configurations actives et le PID du processus maitre Apache. Sur echec
de validation, il restaure uniquement son propre vhost et son activation.

Les deux phases servent une page d'attente HTTP 503, sans aucun PHP ni acces
Laravel. L'absence de dossiers dans l'interface n'est pas un motif pour ouvrir
la base vide : importer, rapprocher et valider les donnees avant d'activer le
pool FPM V2, le worker, Reverb et le vhost applicatif. Le nouveau webroot ne
contient que les challenges ACME ; aucune piece metier n'y est copiee.

### 1. Challenge HTTP du nouveau domaine

```bash
sudo -H -u cofrac2-deploy \
    git -C /var/www/cofrac2 pull --ff-only origin v2 &&
sudo bash /var/www/cofrac2/tools/deploy/configure-production-web.sh \
    --enable-http-challenge --reload-shared-apache
```

Un HTTP 503 sur la racine est volontaire. Seuls les fichiers de challenge
`/.well-known/acme-challenge/<token>` sont servis en HTTP ; les alias globaux
comme phpMyAdmin ne doivent pas traverser cette fermeture.

### 2. Certificat dedie, sans installateur Apache

Certbot est deja present dans l'inventaire serveur. Utiliser `certonly --webroot`,
jamais `--apache` ni `--standalone` : aucun arret de serveur ni reecriture
automatique des anciens vhosts. Les repertoires, comptes ACME et renouvellements
V2 restent distincts de `/etc/letsencrypt` et des certificats existants.
`--config /dev/null` et `--no-directory-hooks` evitent la configuration et les
hooks globaux existants. Renseigner l'email et accepter les conditions dans le
terminal interactif, sans utiliser de faux email dans le depot.

```bash
sudo certbot certonly --webroot \
    --config /dev/null --no-directory-hooks \
    --config-dir /var/lib/cofrac2-letsencrypt \
    --work-dir /var/lib/cofrac2-certbot-work \
    --logs-dir /var/log/cofrac2-certbot \
    --webroot-path /var/lib/cofrac2-acme \
    --cert-name cofrac2.geniuscontrole.com \
    --domain cofrac2.geniuscontrole.com
```

En cas d'echec, conserver le vhost HTTP et lire le diagnostic : ne pas multiplier
les demandes de certificat ni desactiver un ancien site pour liberer le port 80.

### 3. HTTPS ferme pendant la reprise

```bash
sudo bash /var/www/cofrac2/tools/deploy/configure-production-web.sh \
    --enable-https-maintenance --reload-shared-apache
```

Le script controle nom, duree de validite et confiance TLS par une requete locale
avec SNI, sans `--insecure`. HTTP redirige temporairement vers HTTPS, sauf le
challenge de renouvellement. Le certificat et la cle restent uniquement dans
le stockage Certbot dedie ; aucune copie dans le depot ni le webroot.
Verifier ensuite `https://cofrac2.geniuscontrole.com` depuis un navigateur
exterieur : une page d'attente 503 est normale, pas un echec TLS.

### 4. Renouvellement automatique propre a la V2

```bash
sudo bash /var/www/cofrac2/tools/deploy/enable-production-certificate-renewal.sh \
    --enable-dedicated-renewal
```

Ce script installe uniquement `cofrac2-certificate-renewal.service/.timer` et
`/usr/local/sbin/cofrac2-renew-certificate`. Le timer controle le certificat
deux fois par jour avec delai aleatoire. Le hook recharge gracieusement Apache
uniquement apres renouvellement effectif, et seulement si `configtest` reussit.
Ne modifier aucun timer ni renouvellement Certbot global. Le rechargement du
gestionnaire systemd ne redemarre pas les services applicatifs existants.

Test reel HTTP/HTTPS sur Apache 2.4 jetable, sans reseau externe ni port publie :
challenge lisible, fermeture des routes/applications/alias globaux, validation
TLS avec autorite de test locale, vhost initial inchange, refus sans consentement
au reload et retour arriere sur configuration invalide ou echec du controle TLS.
L'emission et le renouvellement Let’s Encrypt reels restent des controles serveur.

## Correctifs de dependances avant la production

L'audit du verrouillage V2 initial revelait 27 alertes sur sept bibliotheques.
Une mise a jour ciblee compatible avec PHP 8.4.1 corrige ces alertes, sans
changement de version majeure : Guzzle 7.16.0, PSR-7 2.13.2, Laravel 13.38.0,
CommonMark 2.10.4, Flysystem 3.36.0, HTTP Foundation/Yaml 8.1.9 et deux
dependances necessaires (Promises 2.6.0, Prompts 0.3.26).
Le minimum PHP declare et la plateforme de resolution sont maintenant 8.4.1.
Ces modifications sont realisees localement, jamais par un `composer update`
sur le serveur. L'audit Composer ne signale plus de vulnerabilite connue,
et les 1 098 tests PHP passent (8 957 assertions).

## Stockage documentaire et suites

Le lecteur `CollectedDossierDocuments` pourra lire la copie privee V2 a partir
d'une racine et d'un manifeste complets regeneres pour cette copie. La solution
initiale de lecture des originaux en place est abandonnee selon le perimetre
confirme ci-dessus. Le stockage natif des nouveaux uploads reste prive et
distinct ; aucune archive historique ne doit etre exposee par `public/storage`
ni aucun `.htaccess` ou executable historique active dans la V2.

Apres les controles : preparer la cle de deploiement GitHub limitee au depot,
cloner la revision V2 publiee, installer le runtime dedie et preparer la reprise
sur une base distincte. Les scripts `*-demo` du CT 124 ne ciblent pas ce serveur
et ne doivent pas y etre executes. Configurer ensuite le nouveau vhost, DNS et
TLS pour l'URL temporaire ; conserver la bascule du domaine historique pour
la fin de recette et la derniere reprise coherente.

Au stade de cet inventaire, aucun acces GitHub, clone, installation de paquet,
migration, changement DNS ou modification de Coffrac n'a ete effectue par l'agent.

## Copie documentaire complete : preparation du stockage prive

`tools/deploy/prepare-production-documents.sh` est independant de Laravel et de
MySQL : il n'utilise aucun `.env`, aucun credential SQL et n'execute aucun code
Coffrac. Il ne recharge, demarre ni arrete aucun service. Il refuse un autre
hostname que `ns365601`, un appel non root, des chemins symboliques ou une
preparation V2 absente. Une seule operation documentaire peut tourner a la fois.

Les six racines inspectees sont `public/documents`, `public/pdf`, `public/media`,
`public/signature`, `public/lot_dossier`, `storage/app`, sous le seul projet
`/home/ubuntu/www/coffrac_preprod`. Aucun filtre sur les dossiers factures, aucun
besoin de changer les droits de l'ancienne application. Les fichiers non
references dans la base sont aussi copies : le rapprochement DB signalera les
orphelins au lieu de les supprimer.

### 1. Inventaire sans copie

```bash
sudo bash /var/www/cofrac2/tools/deploy/prepare-production-documents.sh \
    --inventory-all-documents
```

Conserver le chemin `INVENTORY=...` affiche. La sortie terminal ne contient que
les compteurs, pas les noms des pieces. Les details restent dans un nouveau
repertoire root `0700` sous `/var/lib/cofrac2-production/documents-inventory-*`.
L'inventaire produit un JSONL et deux listes NUL-delimitees avec leurs empreintes.
Ne jamais reutiliser le manifeste filtre de la demonstration du 14 octobre.

Les liens symboliques et fichiers speciaux ne sont pas suivis/copies. Le code,
`.htaccess`, `.user.ini`, `.env*` et les metadonnees connues sont signales mais
non reutilises. Les extensions ou noms non reconnus sont conserves en quarantaine
privee, sans acces applicatif. Les fichiers vides sont copies mais exclus de la
liste servable. Toute erreur de lecture annule le scellement de l'inventaire.

### 2. Copie physique reprenable, apres examen du volume

```bash
INVENTORY="/var/lib/cofrac2-production/documents-inventory-CHEMIN-RETOURNE"
sudo bash /var/www/cofrac2/tools/deploy/prepare-production-documents.sh \
    --copy-all-documents "$INVENTORY"
```

Destination fixe : `/srv/cofrac2-document-archive/files`, hors de tout webroot.
La hierarchie des six racines est conservee. Un marqueur d'identite prive interdit
l'adoption d'un repertoire tiers. Dossiers `0700`, fichiers `0600`, pas de bit
executable, symlink, hardlink, reprise d'owner/groupe/ACL/xattr de la source.
Une reference source partagee ou hardlinkee devient une copie physique distincte.
Le transfert ne comporte ni `--delete`, ni `--inplace`, ni `--copy-links`, ni
recursion sur un chemin transforme en repertoire pendant la preparation.
Les fichiers source et leurs permissions ne sont jamais modifies par le script.

Avant copie, les identites, tailles et horodatages source doivent encore
correspondre a l'inventaire. Sinon, generer un nouvel inventaire et reprendre
vers la meme archive, sans effacer les copies deja presentes. La place requise
comprend la croissance restante, un fichier temporaire de taille maximale et
une reserve de 50 Gio. La reserve est surveillee toutes les cinq secondes ; une
mesure impossible ou insuffisante interrompt le transfert. D'autres services
peuvent consommer du disque : ce controle ne remplace pas la supervision hote.

La copie est limitee a 32 Mio/s, en priorite CPU/I/O basse, avec fichiers partiels
reprenables et synchronisation disque des fichiers recus. Pour environ 217 Gio,
le debit plafond seul represente pres de deux heures ; les petits fichiers,
les acces disque et les controles s'ajoutent. Le terminal reste occupe et montre
la progression. Ne pas l'interpreter comme un blocage avant de lire le resultat.

### 3. Verification de contenu obligatoire

```bash
sudo bash /var/www/cofrac2/tools/deploy/prepare-production-documents.sh \
    --verify-all-documents "$INVENTORY"
```

Cette phase lit et calcule SHA-256 sur chaque original ET chaque copie. Elle
verifie aussi l'independance des fichiers, les permissions et une nouvelle passe
de metadonnees source apres les hashes. Les pieces absentes, remplacees, devenues
symboliques ou corrompues empechent `copy_verified=true`. Les extras destination
sont conserves et signales, jamais supprimes. Les resultats et hashes restent
prives dans un nouveau `/var/lib/cofrac2-production/documents-run-*`.

Un code retour rsync 0, une taille identique ou un timestamp identique ne
prouvent pas l'integrite du contenu. Si le controle signale une corruption de
copie alors que la source est toujours identique a l'inventaire, le mode explicite
suivant force une comparaison de contenus pour reparer la copie, puis il faut
reverifier. Il ajoute une lecture complete et ne doit pas masquer un original
qui a change : dans ce dernier cas, refaire d'abord un inventaire.

```bash
sudo bash /var/www/cofrac2/tools/deploy/prepare-production-documents.sh \
    --repair-copy-all-documents "$INVENTORY"
sudo bash /var/www/cofrac2/tools/deploy/prepare-production-documents.sh \
    --verify-all-documents "$INVENTORY"
```

### Limites et suite

Les employes continuent de travailler : l'ensemble n'est pas une photographie
atomique SQL/fichiers, et un nouveau document apres inventaire n'entre pas dans
cette selection. `final_cutover_ready` et `database_links_verified` restent
explicitement faux, meme apres hashes conformes. La copie initiale permet
seulement de preparer le volume ; une collecte finale, un inventaire et un passage
differentiel coherents restent necessaires avant bascule.

Aucun droit de traverse au runtime V2, aucun parametre `CRM_COLLECTED_DOCUMENTS_*`
et aucun acces HTTP ne sont actives par ces outils. La liste servable est relative
a `files/public/documents`, mais ne doit pas etre branchee avant rapprochement
avec les metadonnees et audiences de la base finale. Les autres racines restent
privees jusqu'a leur traitement explicite. Ne supprimer aucun original : recette,
controle d'independance et sauvegarde restaurable externe sont requis avant toute
approbation distincte de suppression.

Verification locale : tests unitaires de chemins, contenu, permissions et
inventaires alteres, plus `tools/deploy/tests/check-production-documents.sh`
dans un conteneur jetable sans reseau et sans montage des vrais repertoires.
La fixture teste interruption/reprise rsync, manque de place, checksum d'une
copie corrompue a taille/mtime inchanges, reparation explicite et absence de tout
appel SQL ou service. Elle compare aussi les contenus, identites et metadonnees
originaux avant/apres ; aucune commande de fixture ne doit tourner sur l'hote.

### Copie initiale validee sur le serveur

Sortie communiquee par l'operateur le 24 octobre 2026 :

- Inventaire : `/var/lib/cofrac2-production/documents-inventory-20261023T190847Z-qDf2CmAZ`.
- Verification : `/var/lib/cofrac2-production/documents-run-20261023T225113Z-oFnSjkVt`.
- 126447 fichiers et 232349323775 octets verifies, zero anomalie et zero extra.
- 53 fichiers vides et 63 en quarantaine conserves, sans exposition.
- `copy_verified=true`, `JOB_EXIT_CODE=0`, verification terminee le
  `2026-10-24T01:29:47+00:00` (03:29:47 heure de Paris).
- `database_links_verified=false`, `final_cutover_ready=false` : ce resultat
  ne prouve ni le rapprochement SQL, ni une photographie finale atomique.

### 4. Rapprochement de preparation avec les references SQL

Le nouveau controle ne charge ni Laravel, ni le `.env`, ni MySQL sur le serveur.
Le Mac extrait uniquement les identifiants, chemins, audiences et empreintes
des lignes depuis le dataset de production scelle. Le paquet de references ne
contient aucun hash de mot de passe, jeton, texte de commentaire ou questionnaire.
Les noms de fichiers peuvent contenir des donnees personnelles : paquet prive,
jamais dans Git, un webroot, un ticket ou une piece jointe publique.

```bash
php -d memory_limit=512M tools/fixtures/production/export-document-references.php \
    "$HOME/Downloads/coffrac-production-20261023/dataset-native-20261023" \
    "$HOME/Downloads/coffrac-production-20261023/references-NOUVELLE-SORTIE"
```

Sur le dump de production du 23 octobre, l'extraction donne 104932 documents de
dossiers, 2 `fiche_document` et 2 `media`. Les 4365 champs `dossier_fiches.rapport`
renseignes sont des questionnaires JSON, pas des fichiers : ils restent dans
l'archive metier. Les champs explicitement fichiers `rapport_pdf` et `signature`
sont egalement exportes s'ils sont renseignes (zero dans cette photographie).

Le paquet autonome distribue a l'operateur comprend les scripts
`stage-document-reconciliation.sh`, `reconcile-production-documents.sh`,
`reconcile-documents.php`, les deux bibliotheques dans `lib/`, `README.txt` et
les trois fichiers scelles dans `references/`. `SHA256SUMS` couvre chaque fichier.
L'entree `stage-document-reconciliation.sh INVENTORY VERIFICATION` controle le
paquet, en cree une copie root privee dans un nouveau repertoire sous
`/var/lib/cofrac2-production`, puis appelle le rapprochement. Aucun checkout
applicatif ou secret de production n'est remplace.

Si les references ont deja ete installees en root prive :

```bash
sudo bash tools/deploy/reconcile-production-documents.sh \
    /var/lib/cofrac2-production/document-references-PREPARATION/references \
    /var/lib/cofrac2-production/documents-inventory-20261023T190847Z-qDf2CmAZ \
    /var/lib/cofrac2-production/documents-run-20261023T225113Z-oFnSjkVt
```

Le controle valide le scellement et la couverture de l'inventaire, du rapport
SHA-256 reussi et de chaque reference. Les copies doivent toujours etre privees,
regulieres, independantes et de la taille attendue. Leurs contenus ne sont pas
rehashes : `copy_content_rehashed=false`, la preuve est celle de la verification
initiale. Une modification de contenu de meme taille n'est donc pas redetectee
ici ; le passage differentiel final avec verification complete reste obligatoire.

La correspondance automatique autorisee est exacte : `dossier_document.path`
vers `files/public/documents/PATH`, sans recherche approximative, basename de
secours, URL distante, normalisation de casse ou decodage d'URL. Les references
catalogue/media/rapport/signature attendent un traitement de portee explicite ;
leur presence dans une autre racine ne prouve pas une autorisation de dossier.

Le rapport et les listes `links.jsonl`, `issues.jsonl`, `unreferenced.jsonl` restent
root prives. Les documents absents, vides, en quarantaine, sans proprietaire ou
aux chemins dangereux sont signales sans suppression. Une meme copie peut
correspondre a plusieurs lignes : chaque dossier, identifiant source et audience
reste distinct. Le prive l'emporte toujours sur le drapeau delegataire. L'empreinte
de la ligne source permet un futur controle du contenu metier contre l'import.

`complete=true` signifie que toutes les references ont ete traitees, pas que
toutes ont ete retrouvees. `all_references_resolved` rend cette distinction
explicite. `database_links_verified=false`, `serving_enabled=false` et
`final_cutover_ready=false` restent obligatoires : pas de DB V2 consultee,
pas de droit runtime ouvert et pas d'import natif effectue par ce controle.

### Resultat du rapprochement initial et revue des exceptions

Rapport fourni par l'operateur le 24 octobre :
`/var/lib/cofrac2-production/documents-reconciliation-20261024T092837Z-76MciFyx/report.json`.
Le paquet de references root prive est dans
`/var/lib/cofrac2-production/document-references-20261024T092833Z-c8NRTzpI`.

- 104936 references traitees, dont 104785 retrouvees et 104455 fichiers lies
  distincts ; 330 references supplementaires partagent un fichier.
- 32745 documents internes, 70893 client uniquement, 1294 client et delegataire.
- 59 references en quarantaine, 72 absentes de l'inventaire verifie, 16 fichiers
  vides, 4 pieces de portee a verifier : 151 references restent indisponibles.
- 21918 fichiers conserves sans rattachement de dossier prouve. Ne pas les
  assimiler a des dechets : autres racines, fichiers generes, pieces annexes ou
  decalage entre dates SQL et inventaire sont notamment possibles.

`review-production-document-issues.sh INVENTORY VERIFICATION RECONCILIATION`
est un paquet autonome, independant du checkout. Il comprend le script, le CLI
`review-document-issues.php`, `lib/CoffracDocumentArchive.php`,
`lib/CoffracDocumentIssueReview.php`, `README.txt`, et leurs empreintes dans
`SHA256SUMS`. Il valide les preuves existantes, installe ses seuls outils en root
prive et conserve le meme verrou documentaire que copie et rapprochement.

Le diagnostic recoupe les exceptions de l'inventaire, observe par `lstat` les
chemins source exacts et signale les candidats exacts dans les six racines
deja verifiees. Il ne lit pas le contenu des originaux, n'execute aucun fichier,
ne consulte aucune DB, ne suit pas les symlinks observes et n'appelle aucun
service. Les classes suivantes sont distinguees : fichier exclu comme code ou
configuration, absence persistante, source presente mais hors inventaire,
quarantaine, fichier vide ou repare depuis la copie, portee/proprietaire non
prouves. Aucun candidat n'est rattache automatiquement : un nom identique
dans une autre racine n'est pas une preuve d'appartenance ou d'audience.

Le terminal ne montre que des compteurs et des noms de classes connus. Les
identifiants, chemins encodes et candidats restent dans `issues-review.jsonl`
root prive, accompagne du rapport et de leurs empreintes. La repartition des
fichiers sans reference est affichee uniquement par racine, jamais par nom.
Un fichier present actuellement n'est pas considere copie ou valide : un
nouvel inventaire et un passage differentiel avec hashes restent requis.

Les 151 references en revue ne seront ni supprimees, ni remplacees par des
pieces fictives, ni ouvertes aux portails pour contourner les controles.
La politique de traitement des exceptions et les derniers rapprochements
restent a approuver avant d'activer une reprise de production.

Diagnostic fourni ensuite par l'operateur :
`/var/lib/cofrac2-production/documents-issue-review-20261024T094528Z-Og3i6UdK/report.json`.
Les 72 references absentes de l'inventaire se repartissent en 67 chemins encore
absents de Coffrac et 5 fichiers exclus comme code/configuration. Les 59 references
en quarantaine, 16 fichiers vides et 4 pieces de portee non prouvee restent a
examiner. Quatre references ont au moins un candidat exact dans une autre racine,
ce qui ne constitue pas un rattachement valide. Les fichiers sans reference
prouvee se repartissent en 20578 sous `public/documents`, 324 sous `public/pdf`
et 1016 sous `public/media` ; ils sont tous conserves.

### 5. Verification des liens dans la repetition native, sans deuxieme gestion documentaire

`App\Services\Coffrac\DocumentReconciliationPlan` lit la copie portable du
rapprochement : `links.jsonl`, `issues.jsonl`, `unreferenced.jsonl`, `report.json`
et leur `SHA256SUMS`. Il ne demande ni les documents, ni la source Coffrac. Les
fichiers doivent rester prives, non symboliques et de meme proprietaire que leur
repertoire. Le montage de conteneur est en lecture seule ; le lecteur accepte
le proprietaire hote au lieu de lui imposer l'UID root du conteneur.

Le scellement, la couverture, les identifiants et chaque audience sont controles
contre `DocumentReferenceExport` et le dataset metier exact. Le SHA-256 du dump
ET le fingerprint du dataset doivent correspondre : un plan du 23 octobre ne
peut pas valider une collecte finale plus recente. Les liens dangereux ou de
portee non prouvee ne peuvent pas etre declares disponibles. Le lecteur
controle toutes les lignes avant de rendre le plan utilisable, et reverifie les
empreintes apres lecture pour refuser une modification intermediaire.

`NativeDocumentAudit` est volontairement limite a la cible de repetition isolee,
avec le meme garde-fou avant connexion SQL que l'importeur natif. Il exige la
reprise du meme dataset et verifie les `legacy_records` existants par lots de
400 : dossier parent natif, ligne metier complete, audiences selon le service
existant `ClientAccess`, absence de masquage et d'override. Aucun doublon n'est
cree dans `dossier_documents`, aucun droit n'est corrige automatiquement et aucun
fichier n'est ouvert. Les annexes sont comptees separement, sans parent invente.

Apres rapatriement prive des seuls rapports du serveur, exemple sur le Mac avec
une nouvelle destination de repetition :

```bash
bash tools/fixtures/production/rehearse.sh \
    "$HOME/Downloads/coffrac-production-20261023/dataset-native-20261023" \
    "$HOME/Downloads/coffrac-production-20261023/repetition-documents-NOUVELLE-SORTIE" \
    "$HOME/Downloads/coffrac-production-20261023/document-links-20261024"
```

Le plan, le code et le dataset sont montes en lecture seule. MySQL est jetable,
sans port publie et sans acces reseau externe ; le `.env` local n'est pas charge.
Le rapport ajoute `document_verification`. Son drapeau
`native_database_links_match_plan=true` prouve le rapprochement des metadonnees
dans cette repetition uniquement : il ne vaut ni verification physique locale,
ni ouverture des fichiers en production, ni validation finale de bascule.

Les 147 lignes de documents de dossier non liees ne doivent pas etre supprimees
de l'archive native et les 4 annexes restent a traiter a part. La reprise finale
et l'interface conserveront l'indisponibilite des fichiers absents/vides et le
blocage des pieces en quarantaine ou exclues. Ne pas presenter ces absences
preexistantes comme des fichiers perdus pendant la copie. La recherche dans une
sauvegarde externe et tout traitement de quarantaine restent des operations
distinctes a valider, sans suppression des preuves.

Repetition documentaire reelle validee le 24 octobre, apres rapatriement du
plan serveur. Rapport local prive :
`~/Downloads/coffrac-production-20261023/native-documents-rehearsal-20261024-vktT65AQ/report.json`.
Empreinte du plan portable :
`08b5d770a972b75a4e83ba2ad4720c96b1daeeba93aee97468755023cb4f4646`.
Le dataset reste celui du dump de production du 23 octobre, pas la demonstration.

- 104932 lignes documentaires rapprochees avec l'archive native : dossier parent,
  metadonnees et droits identiques. `native_database_links_match_plan=true`.
- 104785 references liees dans cette photographie, 147 documents indisponibles
  conserves et 4 annexes hors dossier laissees en revue.
- Audiences identiques : 32745 internes, 70893 client uniquement, 1294 partagees.
- Zero document natif duplique, zero ligne native modifiee par le controle,
  aucun original lu et aucun acces de fichier ouvert.
- Effectifs natifs inchanges : 289 comptes dont le seul super-admin seed,
  17624 dossiers, 16986 fiches, 19356 RDV exploitables, 187 organisations externes,
  196151 activites, 358257 lignes source archivees et 14181 preuves de facturation
  couvrant 14177 dossiers distincts.
- Hashes de comptes source identiques : 288/288. Quatre profils atypiques
  desactives, portails externes encore fermes, zero session/jeton/job reactive.
- Le second passage du meme import ne cree aucun doublon. Les deux conteneurs
  et leur volume SQL jetables ont ete supprimes a la sortie.

Ce succes clot la verification des liens documentaires pour cette collecte
uniquement. `native_import_ready=false` et `final_cutover_ready=false` restent
justifies par les correspondances metier restantes (droits externes,
qualifications/durees, lots/satisfactions, modeles mail/SMS), les donnees incompletes
et la collecte finale coherente avant bascule. Les 1092 RDV non projetables restent
dans l'archive source ; ne pas les compter comme des rendez-vous natifs exploitables.

### 6. Modeles de communication et limites des donnees techniciens

`LegacyTemplateText` lit les champs UTF-8 des anciens snapshots ou les couples
`*_base64` / `*_charset=utf32` du nouvel export. Le charset MySQL est decode en
UTF-32 big-endian, avec verification de validite et de retour aux octets source.
Les coupures de ligne de `TO_BASE64()` MySQL sont acceptees ; les autres blancs
ou variantes non canoniques sont refuses. Ce cas est teste avec des lignes de
76 caracteres, comme dans le dataset reel.
Les representations concurrentes, encodages inconnus, controles, octets invalides
ou tailles excessives sont refuses, sans remplacement silencieux. L'archive
`legacy_records` conserve les octets encodes originaux et leur empreinte.

`NativeCommunicationTemplates` s'execute uniquement dans la repetition isolee,
avec le garde-fou de l'importeur avant connexion SQL. Il refuse un catalogue mail
natif non vide. Les modeles acceptes reutilisent `mail_templates`, avec un slug
stable `coffrac-mail-ID` et la correspondance d'identifiants dans le rapport prive.
Ils sont tous desactives, sans expediteur ni auteur technique invente. Aucune
configuration SMTP n'est deduite de l'ancien texte ou importee depuis le `.env`
Coffrac. Choisir un expediteur et valider chaque modele avant activation.

Les variables Coffrac connues sont traduites vers celles du rendu natif :
beneficiaire, adresse, technicien, societe et date/plage complete du rendez-vous.
Le texte litteral est protege contre une reinterpretation Markdown et les retours
a la ligne sont conserves. Aucun Blade/PHP n'est evalue. Une variable inconnue,
du HTML ou autre balisage a revoir, un sujet multiligne ou une limite native
depassee laisse le modele uniquement dans l'archive, avec une raison explicite.
Le sujet et le corps sont reverifies apres expansion des variables de modele.

Les SMS n'ont pas de deuxieme catalogue : `DossierSmsService::templates()` lit
les deux formats de texte dans les memes `legacy_records` existants. Les lignes
endommagees, ambigues ou vides apres nettoyage sont ignorees et signalees dans
le rapport de reprise. L'apercu/confirmation explicite et le controle des variables
manquantes restent ceux du service SMS existant. Lire ou reprendre un modele
n'active pas SMSFactor, ne cree pas de SMS/job et ne contacte aucun fournisseur.
La repetition garde les SMS desactives et le mail sur le transport local log/array.

Le champ utilisateur Coffrac `dpt` ne prouve pas un secteur d'intervention : pour
les 63 techniciens du dump, 23 valeurs sont absentes, 21 ressemblent a un code
departement, 18 a un code postal et une est libre. Ni cette valeur, ni l'adresse,
ni les anciens RDV ne doivent generer automatiquement de `department_user`.
Les 63 comptes sont donc signales pour rapprochement de leurs secteurs,
y compris ceux deja inactifs ; leurs donnees source restent archivees. Les durees
de prestation restent egalement a valider : ne pas presenter la valeur native
par defaut comme une duree issue de Coffrac.

Decision explicite de l'operateur le 24 octobre : chaque technicien importe
recoit par defaut toutes les prestations natives Coffrac. La reprise cree les
`service_user` correspondants, jamais pour les autres profils ou le super-admin
seed et jamais pour la prestation technique d'occupation creee pour les RDV
externes. Un compte inactif reste inactif ; ces habilitations ne le reactivent pas.
Le rapport distingue cette politique explicite de toute deduction historique.

Les secteurs seront repris depuis une nouvelle collecte de l'ancien
TechCalendar, par correspondance exacte d'e-mail normalise, pas depuis le vieux
snapshot de demonstration. `prepare-techcalendar-export.php CHEMIN --planning-only`
genere un collecteur autonome en lecture seule : departements, techniciens,
affectations de departements et durees des prestations. Pas de mots de passe,
configurations SMTP/API, dossiers, documents ou comptes externes. Il refuse une
configuration demo/test/simulation et ne demarre pas les providers Laravel.
Le snapshot transactionnel est termine par rollback ; seuls l'export compresse
et son checksum sont ecrits dans un nouveau repertoire prive hors du projet.

Repetition reelle validee ensuite dans MySQL 8.0.46 jetable, avec les secteurs
encore en attente :
`~/Downloads/coffrac-production-20261023/native-business-rehearsal-20261024-Be62ve4B/report.json`.
Les 14 mails sont repris, tous desactives et sans expediteur ; les deux SMS
sont lisibles dans le catalogue existant. Les 63 techniciens ont chacun les
57 prestations Coffrac, soit 3591 affectations natives. Aucun departement n'a
ete deduit du champ `dpt` et aucun compte source n'a ete reactive.

Les autres effectifs restent identiques a la repetition documentaire precedente,
avec 288 hashes de comptes preserves, le seul super-admin seed, zero portail
externe active, zero session/jeton/job importe et zero message sortant. Le second
passage ne cree aucun doublon. Le rapprochement des 104932 documents de dossier
contre le meme plan portable reste valide, sans modification ni ouverture de
fichier. Les deux conteneurs et leur volume sont supprimes en sortie.

La suite complete comprend alors 1211 tests et 9408 assertions, tous passes.
Ce resultat ne constitue toujours pas une importation ou une ouverture de la
production ; les droits externes, les secteurs et durees a rapprocher, les lots
et les dernieres donnees coherentes avant bascule restent a traiter.

### 7. Reprise des secteurs depuis la collecte TechCalendar actualisee

L'export de la V1 conservee dans `/var/www/TechCalendar` sur le CT TechCalendar
a ete collecte le 24 octobre a 20 h 27 (Europe/Paris) puis rapatrie sur le Mac.
Il ne provient ni de la demo V2, ni du snapshot du 14 octobre. Empreinte gzip :
`433509bf54661728440fe8b8cb46e327e6484d4c6b12e2014740311bbd870a9e`.
Repertoire prive local :
`~/Downloads/coffrac-production-20261023/techcalendar-planning-20261024`.
Il contient 101 departements, 13 techniciens, 86 affectations et 20 prestations.

`TechCalendarPlanningSnapshot` exige cette empreinte fournie independamment du
fichier. Il controle permissions privees, absence de symlinks, proprietaire,
limites de taille gzip/JSON, origine V1 production, schemas exacts, comptages,
identites, profils techniciens et integrite des affectations. Aucune colonne
supplementaire ou credential ne peut etre acceptee dans les lignes.

`CoffracNativeImporter::rehearse()` peut recevoir cette seconde source en option.
`NativeTechCalendarPlanning` utilise uniquement une egalite d'e-mail normalise
(trim et casse), jamais un nom ou un identifiant suppose commun aux deux bases.
Les e-mails absents/ambigus, les comptes TechCalendar inactifs et les departements
inconnus restent en revue. Aucun compte n'est cree, reactive ou change de profil.
Le departement principal et les affectations d'intervention restent distincts ;
les horaires sont copies uniquement s'ils sont coherents. Une duree moyenne
n'est reprise que pour un libelle Coffrac identique et non ambigu, sans modifier
la duree historique des RDV. Les habilitations aux 57 prestations ne changent pas.

Le rapport conserve l'empreinte des deux sources. Un second passage avec une
collecte planning differente (ou retiree) est refuse avant tout changement. Les
lectures/projections restent limitees a la repetition isolee, sous la transaction
native globale ; il n'existe toujours pas de commande d'import de production.

Exemple local, avec une nouvelle sortie et une collecte documentaire deja verifiee :

```bash
bash tools/fixtures/production/rehearse.sh \
    "$HOME/Downloads/coffrac-production-20261023/dataset-native-20261023" \
    "$HOME/Downloads/coffrac-production-20261023/repetition-planning-NOUVELLE-SORTIE" \
    "$HOME/Downloads/coffrac-production-20261023/document-links-20261024" \
    "$HOME/Downloads/coffrac-production-20261023/techcalendar-planning-20261024" \
    433509bf54661728440fe8b8cb46e327e6484d4c6b12e2014740311bbd870a9e
```

Repetition reelle validee dans MySQL 8.0.46 jetable :
`~/Downloads/coffrac-production-20261023/native-planning-rehearsal-20261024-PNWU5UPF/report.json`.
Les 10 comptes rapproches recuperent 68 affectations de departements et leurs
horaires. Les 53 autres comptes Coffrac, dont 41 actifs, n'ont pas de correspondance
exploitable dans cette collecte. Trois techniciens TechCalendar ne sont pas
crees dans Coffrac par la reprise. Seule la duree de `AGRI TH 117` est reprise
par libelle identique (90 minutes) ; les 56 autres restent a rapprocher/valider.
Les 3591 habilitations, 288 hashes source, effectifs metier et liens documentaires
sont preserves ; aucun job, message, portail ou acces fichier n'est active.

Limite constatee : les dix comptes rapproches n'ont aucun GPS de depart dans
la source Coffrac et la collecte planning ciblee n'exportait pas ceux de
TechCalendar. Il reste donc necessaire de lire les reglages complets, incluant
points de depart, absences et anciennes correspondances de prestations. La
commande generee avec `--production-settings` reutilise le collecteur de
references complet deja existant, sous le meme garde-fou d'origine production.
Elle n'exporte aucun mot de passe, token, session, parametre SMTP/API ou contenu
de fichier et ne change aucun service. Les anciennes correspondances serviront
uniquement de preuve pour la migration, sans recreer une gestion de connecteur.

Paquet autonome de complement prepare sur le Mac :
`~/Downloads/cofrac2-techcalendar-settings-20261024-OZUHdGoW`.
`fetch-techcalendar-settings.sh` verifie son paquet local, transmet le collecteur
en entree standard SSH au seul CT `root@10.100.0.124` et recupere les deux fichiers
prives automatiquement. Il n'installe rien dans le projet distant. Les chemins
temporaires et le SHA de retour sont strictement valides avant transfert ; le
manifeste ne peut designer que `references.json.gz`. La verification finale
recoupe le manifeste ET l'empreinte recue par SSH, puis teste gzip. Les executions
factices couvrent succes, chemin distant inattendu et fichier corrompu, sans
appel reseau reel. La suite applicative comprend 1245 tests / 9513 assertions,
tous passes. Ce complement n'a pas encore ete execute par l'agent sur le CT.

### 8. Reglages complets recuperes et rapproches

L'operateur a execute le complement le 24 octobre a 20 h 48 (Europe/Paris).
Le fichier est conserve sur le Mac dans
`~/Downloads/coffrac-production-20261023/techcalendar-settings-20261024-l3PDvJ42`.
Empreinte gzip attendue et verifiee independamment :
`91a9bb5e7c8412c7531d99d3e1d818226f61f68f01fa966a7a07c0989ea242fb`.
Il contient les dix tables du contrat de references : 14 comptes (13 techniciens
et un gerant/admin), 101 departements, 20 prestations, 29 anciens aliases,
209 habilitations, 86 affectations, 10 organisations, un expediteur, zero modele
mail et zero absence. Aucun secret ou contenu de document n'est collecte.

`TechCalendarPlanningSnapshot` accepte maintenant ce contrat complet OU le
precedent contrat planning cible, sans assouplir le controle de leur schema.
Les colonnes et relations supplementaires sont validees, notamment les cibles
de prestations des aliases et les habilitations. Seuls les profils techniciens
participent aux rapprochements. Le compte admin TechCalendar ne peut pas devenir
un second super-admin ni modifier les privileges d'un compte Coffrac.

La projection verifie egalement l'e-mail et le role du compte natif cible avant
de le modifier. Un point de depart n'est copie qu'avec une adresse exploitable et
une paire GPS numerique finie dans les bornes geographiques ; le couple 0/0 est
refuse comme valeur de remplissage. Aucune geolocalisation n'est inventee et
aucun service de geocodage n'est appele. Une source invalide ne vide pas un point
de depart existant. Les dossiers et leurs adresses ne sont pas modifies.

Les aliases historiques constituent uniquement une preuve de correspondance
pour les durees moyennes. Source `coffrac`, type `COFFRAC`, libelle externe exact
et cible Coffrac existante sont requis. Un rapprochement direct et un alias
vers la meme cible sont dedupliques ; des cibles contradictoires restent en
revue. Le rapport garde l'identifiant du service TechCalendar et des aliases
utilises. Aucun alias n'est insere dans la V2, aucun catalogue natif n'est fusionne
ou renomme et aucune duree de rendez-vous historique n'est changee. Les anciennes
209 habilitations ne remplacent pas la politique explicite des 3591 habilitations.

La source actuelle n'a aucune absence, ce qui est verifie dans le rapport. Un
futur export non vide ne doit pas etre accepte silencieusement : ce contrat ne
porte pas le fuseau source, donc ces lignes restent en revue temporelle/identitaire
et ajoutent un verrou de reprise explicite, sans insertion ou auteur invente.

Repetition complete reelle validee dans MySQL 8.0.46 jetable :
`~/Downloads/coffrac-production-20261023/native-settings-rehearsal-20261024-tXLGiaMi/report.json`.
Elle reutilise le meme dump Coffrac de production du 23 octobre et le meme plan
documentaire scelle, avec cette collecte TechCalendar plus recente :

- 10 techniciens rapproches, 68 affectations, horaires et 10 points de depart GPS.
- 29 durees natives reprises avec preuve ; 28 prestations encore sans duree
  rapprochee, gardant la valeur native de 60 minutes a faire valider.
- 53 techniciens Coffrac sans correspondance, dont 41 actifs, sans secteur deduit.
  Trois techniciens TechCalendar ne sont pas ajoutes ou transformes en comptes Coffrac.
- 289 comptes natifs dont un seul super-admin seed ; 288 hashes source inchanges,
  3591 habilitations, 17624 dossiers, 16986 fiches et 19356 RDV exploitables.
- 104932 documents de dossier rapproches, audiences inchangees, aucun document
  natif duplique, aucune ouverture de fichiers ni lecture des originaux.
- Aucun portail, job, jeton ou message reactive. Reprise identique sans doublon.

Les conteneurs et le volume SQL ont ete retires en sortie. La suite complete
passe : 1266 tests, 9583 assertions. Cette etape ne modifie pas le serveur et ne
constitue toujours pas une ouverture ou une importation de production. Les
parametres manquants, droits externes, lots et collecte finale coherente restent
distincts ; le rapport conserve `native_import_ready=false` et
`final_cutover_ready=false`.

### 9. Droits externes et preuves de lots/satisfaction

`NativeExternalAccessReview` et `NativeLotSatisfactionReview` completent maintenant
la repetition native. Ils ne changent aucune donnee ni autorisation : leurs
resultats sont des propositions et des listes de revue dans le rapport prive,
pas un script d'ouverture des portails. Le garde-fou de repetition est verifie
avant toute connexion SQL. Aucun nouveau controle d'acces parallele n'est cree :
les categories utilisees sont celles de `PortalCategoryAccess` et les comptes
restent soumis a `ClientAccess` et aux policies natives.

Le controle des 187 comptes externes verifie l'identifiant source, le type
client/delegataire, l'organisation native, le role sans administration, le
portail desactive, toutes les permissions explicitement fausses et les categories
vides. L'ordre des cles JSON ne change pas cette verification (MySQL peut le
normaliser). Les autorisations source mal formees, absentes ou faisant reference
a un statut inconnu ne produisent aucune categorie candidate. Les identifiants
de modules et les champs de portee par compte sont conserves comme preuves,
sans leur attribuer une signification ou des droits non verifies.

Ecart important : la source autorise le statut 4 `RAPPORT GENIUS` aux profils
client (5) et delegataire (7), mais pas le statut 11 `DOSSIERS FACTURER`. La V2
reunit ces deux valeurs historiques dans la categorie `report`. Copier seulement
l'autorisation du statut 4 elargirait donc les dossiers visibles. Initialement,
le rapport ne proposait une categorie que si tous ses statuts source etaient
autorises. L'exception explicite pour `report` a depuis ete validee par
l'operateur (voir section 10) ; la categorie non classee reste en revue. Ce controle ne masque
pas automatiquement tous les dossiers portant un ancien marquage de facturation :
le probleme concerne les valeurs d'etat fusionnees, pas la preuve comptable
independante qui doit rester permanente. Les nouvelles possibilites de correction
et de demande de recontrole restent regies par le workflow V2 ; leur ouverture
effective doit etre validee dans le plan d'acces, pas deduite des anciens modules.

Sur le dump du 23 octobre : huit categories clients sont candidates sans
elargissement (prise RDV, probleme, attente visite, visite, RT, non-conformite,
recontrole, annule). Le delegataire n'avait pas d'equivalence exacte applicable
avant la decision sur `report`, maintenant documentee ci-dessous. Aucun de ces
resultats n'est applique aux droits effectifs pendant la repetition.
Seize affectations de dossier dans le champ client pointent vers un profil source
non client et sont identifiees pour revue ; elles ne sont ni converties en comptes
externes ni rattachees arbitrairement. Les affectations delegataires ont toutes
un type compatible.

Pour les lots, un libelle `numero_lot` n'est pas une cle relationnelle. Le controle
recense les liens explicites, les references orphelines, les lots sans dossiers,
les avis au niveau dossier et ceux au niveau prestation, sans calculer de taux
ou inventer une validation de controle. Une correspondance de libelle ne suffit
jamais a creer une ligne de lot. Les avis dossier ne sont pas recopies vers toutes
les prestations d'un dossier, meme lorsqu'ils sont reconnus comme satisfaisant ou
non satisfaisant. Les contenus de questionnaire ne sont pas interpretes comme un
avis global, un fichier ou un chemin executable.

La collecte reelle contient un enregistrement `lot_dossier`, zero `dossiers.lot_id`
renseigne, 5545 libelles libres et huit avis dossier (sept satisfaisants, un non
satisfaisant). Aucune fiche n'a de `is_favorable` renseigne ; les 4365 contenus de
`dossier_fiches.rapport` restent dans l'archive. Le rapport identifie les dossiers,
leurs prestations et les empreintes des valeurs d'avis, sans publier les libelles
de lots ni les contenus de questionnaire. Aucun lot, rattachement, resultat de
controle ou taux natif n'est cree a partir de ces indications insuffisantes.

Repetition complete validee, avec les memes sources Coffrac, TechCalendar et
documentaires que precedemment :
`~/Downloads/coffrac-production-20261023/native-access-lots-rehearsal-20261024-2v7Lt2T0/report.json`.
Elle conserve les 289 comptes, 288 hashes identiques, 17624 dossiers, 16986 fiches,
19356 RDV, 14177 dossiers historiquement factures et 104932 documents rapproches.
Le second passage est identique et sans doublon ; aucun portail, token, job,
message ou acces fichier n'est active. Les conteneurs et le volume SQL jetables
sont retires en sortie. Suite complete : 1284 tests / 9655 assertions passes.
La validation des droits, les preuves de rattachement et la collecte finale
restent des verrous explicites ; aucun import de production n'est encore expose.

### 10. Acces aux rapports conserve apres facturation

Decision operateur du 24 octobre 2026 : un client ou delegataire affecte conserve
l'acces a `Rapport Genius` apres le marquage de facturation. Le statut metier et
la preuve comptable sont independants ; aucun filtre general sur les facturations
ne doit retirer cet acces. Cette decision ne donne pas acces aux dossiers non
affectes, aux categories desactivees pour le compte, ni aux documents/commentaires
internes ou non partages avec le type de destinataire concerne.

`NativeExternalAccessReview::POLICY_VERSION` identifie la regle
`2026-10-24-report-access-after-billing`. Le rapport conserve les autorisations
Coffrac originales et trace separement l'extension approuvee de la categorie
`report`. Elle n'est candidate que si la source autorise deja `RAPPORT GENIUS`,
et si les seuls statuts supplementaires sont `DOSSIERS FACTURER`. Un profil
autorise seulement aux factures, des droits absents/mal formes ou des references
de statut inconnues ne gagnent pas l'acces au rapport par cette exception.

Les clients ont donc neuf categories candidates (les huit precedentes plus
`report`), les delegataires une (`report`). Les modules, droits d'action et autres
restrictions par compte restent a rapprocher ; `rights_approval_required` reste
vrai pour le plan d'acces global. Les comptes importes restent desactives au
portail, avec permissions fausses et categories vides, tant que l'ouverture n'est
pas explicitement preparee. Un rapport d'import avec une ancienne version de la
politique ne peut pas etre reutilise silencieusement : une nouvelle base de
repetition jetable est requise, sans modifier l'ancienne.

Les tests HTTP couvrent clients et delegataires, avec `RAPPORT GENIUS` et l'ancien
`DOSSIERS FACTURER`, avant/apres insertion d'une preuve comptable. Listes filtrees,
fiches et telechargements restent accessibles selon leurs droits ; contenus
internes, documents client seuls pour un delegataire, dossiers etrangers et
categories revoquees restent bloques. La suite complete passe : 1294 tests /
9745 assertions. Les preuves anti-double-facturation ne sont ni retirees ni
assouplies par cette regle d'acces.

Repetition complete avec la regle confirmee validee dans MySQL 8.0.46 jetable :
`~/Downloads/coffrac-production-20261023/native-approved-report-rehearsal-20261024-fdojmnyp/report.json`.
Les neuf categories candidates clients et la categorie rapport delegataire sont
confirmees, avec les deux extensions approuvees tracees. Les 187 comptes externes
restent verrouilles, les 288 hashes et tous les effectifs metier sont preserves,
ainsi que le rapprochement des 104932 documents et leurs audiences. La reprise
identique est sans doublon, aucun envoi n'est produit et les conteneurs/volume
SQL sont retires. Coffrac original et la base cible de production restent intacts.

### 11. Import serveur de preparation, distinct de la bascule finale

`stage-production-import.sh` et son point d'entree PHP ajoutent uniquement une
preparation dans `cofrac2production`. Le mode repetition reste interdit sur le
serveur : ne pas mettre `APP_ENV=testing` ni activer `COFFRAC_OFFLINE_REHEARSAL`.
Le coeur de projection est reutilise, mais le point d'entree production exige
un contexte CLI strict, le runtime `cofrac2-app`, le projet `/var/www/cofrac2`,
l'URL temporaire, le fuseau Europe/Paris et le compte SQL local limite a la V2.
Les gardes des sous-services n'acceptent cette cible que pendant ce contexte,
referme dans un `finally`. Le mode HTTP et un appel direct au moteur d'import
ne peuvent pas l'activer.

Le paquet contient le dataset metier et ses hashes de comptes, les reglages
TechCalendar, le plan documentaire et la preuve de repetition complete. Il ne
contient ni SQL executable, ni `.env`, ni secret API/SMTP/SMS, ni copie des 232 Go
de documents. Son manifeste a une empreinte attendue transmise separement et
lie les trois sources, leur preuve de repetition, la politique de droits validee
et la revision Git du code. Une entree supplementaire, symbolique, publique ou
modifiee est refusee. Ce paquet contient des donnees personnelles sensibles :
repertoires 0700 et fichiers 0600 pour le transfert, jamais de lien public.

Generation locale, apres commit du code et verification des sources :

```bash
php tools/fixtures/production/prepare-stage-package.php \
    /CHEMIN/DATASET /CHEMIN/PLANNING /CHEMIN/PLAN-DOCUMENTAIRE \
    /CHEMIN/RAPPORT-REPETITION.json /NOUVEAU/PAQUET \
    EMPREINTE_GZIP_PLANNING \
    /var/lib/cofrac2-production/documents-inventory-INVENTAIRE \
    /var/lib/cofrac2-production/documents-run-VERIFICATION
```

Le controle serveur n'initialise pas une nouvelle base et n'en reinitialise
aucune. Il exige les marqueurs de preparation, le checkout propre a la revision
du paquet, le vhost `cofrac2` encore en maintenance HTTPS statique, une
configuration privee non cachee, des moteurs InnoDB et l'absence de triggers ou
events dans la cible. Toutes les tables doivent etre vides, sauf les migrations,
les referentiels techniques de depart et les caches. Il refuse donc aussi un
second import, sans `DELETE`, `TRUNCATE`, `migrate:fresh` ou suppression de base.
La seule migration supplementaire acceptee est celle du suivi d'import Coffrac.

Les empreintes des preuves physiques serveur sont recoupees avec le plan
documentaire et les tailles des copies sont controlees. Ce controle relit les
manifestes mais pas le contenu des 232 Go ; il ne remplace pas le differentiel
et les controles finaux avant bascule. Les fichiers vides, absents ou en
quarantaine restent dans les listes de revue, sans etre exposes ou executes.

Sur le serveur, apres transfert prive du paquet et mise a jour du seul checkout V2 :

```bash
sudo -H -u cofrac2-deploy git -C /var/www/cofrac2 pull --ff-only origin v2

# Controle seul : pas d'import, de migration ni de service.
sudo bash /var/www/cofrac2/tools/deploy/stage-production-import.sh \
    --check /CHEMIN/PAQUET EMPREINTE_MANIFESTE

# Import explicite de preparation, toujours site ferme.
sudo bash /var/www/cofrac2/tools/deploy/stage-production-import.sh \
    --import-staging /CHEMIN/PAQUET EMPREINTE_MANIFESTE
```

L'import prend un verrou propre a la preparation V2 et recopie les entrees dans
un dossier root non modifiable par le runtime. Il demande dans le terminal
l'adresse et le mot de passe du seul super-admin (minimum huit caracteres,
confirmation masquee). Une collision avec un compte Coffrac annule l'import,
sauf si le manifeste scelle approuve explicitement la reprise de ce compte
interne actif via `seeded_admin.source_user_id` et la politique
`reuse_active_internal_account_reset_password`. Le generateur accepte cet ID
comme dernier argument optionnel. Le compte selectionne est alors reutilise
sans doublon : identite, correspondance Coffrac et liens metier conserves ;
seuls ses privileges globaux et son mot de passe sont definis par le seeder.
Un client, delegataire, technicien, profil en revue ou compte inactif est refuse.
Les autres comptes gardent leur hash exact et aucun autre super-admin n'est cree.
Le comptage de reference est diminue d'une seule ligne utilisateur puisque le
super-admin ne constitue plus un compte supplementaire. Le rapport distingue
les hashes sources conserves et l'unique mot de passe reinitialise par le seeder.
Le mot de passe ne figure ni dans les arguments, ni dans
le `.env`, ni dans les logs ; son fichier temporaire root est accessible au seul
runtime le temps necessaire puis supprime en sortie, y compris en cas d'erreur.
Les entrees protegees cessent aussi d'etre accessibles au runtime en sortie.

Une sauvegarde de la cible V2 encore vide est faite avec le seul compte SQL
applicatif (pas avec `debian.cnf`). Les fichiers de code V2 nouvellement recus
obtiennent les memes droits de lecture du runtime que lors de l'initialisation.
Le code reste au deployeur, le runtime ne peut modifier ni le code ni le `.env`.
La migration de suivi est appliquee si elle manque. Cette operation DDL n'est pas
transactionnelle : en cas d'echec ulterieur, ses tables peuvent rester presentes,
mais aucune donnee metier n'est effacee automatiquement.

La transaction d'import englobe la projection, le rapprochement documentaire
natif, les effectifs compares a la repetition, les hashes des mots de passe,
l'absence d'envois/sessions/jetons et une nouvelle verification du paquet. Toute
erreur de ces controles annule les donnees importees. Les audits, modeles mail
inactifs et listes de revue sont conserves ; aucun droit externe n'est ouvert
par le fait d'importer les comptes. Le `.env` est controle inchange en sortie.

Les rapports et la sauvegarde restent sous
`/var/lib/cofrac2-production/native-import-...` en prive. Le marqueur
`STAGING-IMPORTED.json` est ecrit uniquement apres succes ; un incident survenant
apres la validation SQL ne provoque jamais de restauration/destruction aveugle.
Examiner le rapport et la base avant toute reprise manuelle. L'import ne demarre
ni PHP-FPM, ni worker, ni Reverb, et ne recharge pas Apache. Le site reste 503,
les SMS restent desactives/en simulation et les mails non livres (`log`).

Verification automatisee : 1313 tests / 9774 assertions, plus une fixture Docker
MySQL 8.0.46 avec les gardes production actives, une base Coffrac temoin et un
utilisateur PHP sans shell. Elle couvre la cible incorrecte, le mauvais SHA,
une base non vide, l'annulation complete apres une erreur injectee en fin
d'import, le succes sous le compte SQL limite et le refus de doublon. Base,
documents, `.env` et vhost temoins restent inchanges ; aucun service n'est appele.
Le test local avec un paquet reel verifie en plus les volumes et cas de donnees
reels, sans pretendre reproduire la preuve physique distante des 232 Go.

Ces controles n'autorisent toujours pas une bascule finale : les droits externes
restants, parametrages manquants et donnees en revue doivent etre traites pendant
la recette. La photographie SQL coherente et le differentiel documentaire seront
refaits au moment convenu, sans autorisation implicite d'arreter Coffrac original.

### 12. Ouverture de recette interne sur cofrac2 seulement

L'import serveur termine ne demarre aucun service. Le runtime suivant est
prepare exclusivement dans `/var/www/cofrac2`, avec la base `cofrac2production`
et les copies documentaires sous `/srv/cofrac2-document-archive`.
Il ne remplace pas l'ancien Coffrac et ne constitue pas une bascule finale.

Le generateur local construit les assets depuis un `git archive` propre et un
`npm ci --ignore-scripts` neuf, sans `.env` dans le build ni variables VITE
locales. Le paquet prive comprend les assets scelles et seulement les reglages
Mapbox, OpenAI et Global+ TEST autorises. Aucun secret ne doit apparaitre dans
les assets, dans Git ou dans la sortie du terminal. Le manifeste rattache ces
assets a la revision du code, au paquet effectivement importe et aux preuves
documentaires. Transporter ce paquet en 0700/0600, jamais via un lien public.

```bash
bash tools/deploy/prepare-production-runtime-bundle.sh /CHEMIN/PAQUET-IMPORT-APPROUVE
```

Sur le serveur, apres mise a jour du checkout V2 et transfert prive :

```bash
sudo bash /var/www/cofrac2/tools/deploy/configure-production-runtime.sh \
    --prepare /CHEMIN/PAQUET-RUNTIME EMPREINTE_MANIFESTE
```

Cette preparation ne recharge pas Apache et ne demarre aucun service. Elle :

- recoupe le rapport d'import et les preuves de copie, sans rehasher 232 Go ;
- autorise uniquement le runtime a lire les fichiers servables de la copie ;
- conserve les fichiers absents, vides ou en quarantaine hors de la selection ;
- installe un manifeste documentaire non modifiable par PHP, hors du webroot ;
- installe les assets et met a jour uniquement le `.env` V2 ;
- configure les API approuvees sans effectuer de requete reseau externe ;
- conserve SMS desactives/simulation, CAPCEE desactive, mails en log ;
- met `MAIL_DELIVERY_ENABLED=false`, qui bloque aussi les expediteurs SMTP
  dynamiques via l'evenement Laravel `MessageSending` ;
- installe trois unites dediees et inactives : `cofrac2-php-fpm`, `cofrac2-queue`
  et `cofrac2-reverb`, puis verifie leurs configurations ;
- compile les caches Laravel et controle la lecture de chaque document de la
  selection avec l'utilisateur `cofrac2-app` ;
- verifie que les configurations et processus partages sont restes identiques.

PHP utilise son propre maitre FPM et `/etc/cofrac2/php-fpm.conf`, sans modifier
les pools existants ni demarrer/recharger `php8.4-fpm.service`. Le socket dedie
est accessible a Apache ; les workers PHP tournent sous `cofrac2-app`. Les
services ne peuvent ecrire que dans les repertoires runtime de la V2, pas dans
son code ou ses secrets. Le worker utilise un timeout inferieur au retry-after.
Les erreurs FPM et PHP utilisent syslog : `/proc/self/fd/2` ne peut pas etre
rouvert lorsque systemd fournit un socket de journalisation comme stderr.

Si la preparation initiale a reussi avec l'ancien modele de journalisation,
mais que l'ouverture a echoue sur `failed to open error_log (/proc/self/fd/2)`,
ne relancer ni l'import ni `--prepare`. Apres recuperation du correctif Git :

```bash
sudo bash /var/www/cofrac2/tools/deploy/configure-production-runtime.sh \
    --repair-fpm-logging
```

Cette reparation exige le vhost encore statique et les trois services V2
arretes. Elle verifie le `.env` inchange, l'ancien modele PHP exact et que
seuls la journalisation du deploiement, ses tests et sa documentation ont
change depuis la revision preparee. Toute autre modification applicative est
refusee. Le seul fichier `/etc/cofrac2/php-fpm.conf` est remplace par sa version
syslog testee ; les assets, l'import, les droits documentaires et les secrets
restent en place. La nouvelle revision compatible est tracee dans le marqueur
prive, avec sauvegarde de son etat precedent. Aucun service n'est demarre ni
recharge par la reparation. L'ouverture explicite ci-dessous reste obligatoire.
En cas d'echec du demarrage, les etats et journaux des seuls services V2 sont
conserves dans le diagnostic prive avant leur arret de securite.

L'ouverture est une action separee et exige le consentement explicite au
rechargement gracieux du service Apache partage :

```bash
sudo bash /var/www/cofrac2/tools/deploy/configure-production-runtime.sh \
    --open --reload-shared-apache
```

Si `headers` ou `proxy_http` ne sont pas deja charges, l'ouverture ajoute leurs
seules directives `LoadModule` dans le fichier dedie
`/etc/apache2/conf-enabled/cofrac2-runtime-modules.conf`. Elle ne lance pas
`a2enmod`, ne modifie aucun module/site existant et ne redemarre pas Apache.
Ce chargement est global a Apache ; examiner les eventuels blocs conditionnels
des autres vhosts si une politique locale particuliere l'exige.

Le seul vhost `cofrac2` est remplace par son modele applicatif. Seul
`/index.php` est execute par FPM ; PHP ailleurs, dotfiles et alias administratifs
herites sont refuses. Les documents historiques restent hors du webroot et
passent par les autorisations Laravel. Les controles verifient les pages login
et sante, un asset compile, l'authentification obligatoire, le refus des chemins
sensibles, le handshake WebSocket via HTTPS et un vrai aller-retour du worker
sans appel externe. Une erreur remet automatiquement le seul vhost V2 en
maintenance et arrete ses services ; aucune base n'est effacee.

Apres reussite, les trois unites V2 sont activees au demarrage. Aucun cron,
import periodique Coffrac ou envoi reel n'est active. Les comptes externes
restent bloques jusqu'a la validation et l'application de leurs droits.
Verifier aussi dans le navigateur une connexion super-admin et l'ouverture
d'un vrai document. Les appels Mapbox/OpenAI/Global+ sont configures, mais leur
validation reseau n'est pas remplacee par ce controle local.

Retour explicite a la maintenance V2, en conservant ses donnees :

```bash
sudo bash /var/www/cofrac2/tools/deploy/configure-production-runtime.sh \
    --maintenance --reload-shared-apache
```

La collecte SQL coherente actualisee, le differentiel documentaire final,
les droits externes et l'activation des envois restent des etapes distinctes
avant de remplacer le domaine de l'ancien Coffrac. Ne jamais relancer l'import
initial sur la base peuplee et ne pas utiliser les scripts demo du CT 124 ici.

### 13. Correctif de recherche des comptes et adresses deja utilisees

Le correctif conserve l'unicite globale des emails, y compris pour les comptes
internes desactives et les comptes externes importes. L'erreur precise le type
de compte et propose son ecran de gestion autorise. Une recherche sans resultat
peut aussi proposer ce lien ; le statut « Tous » inclut les internes desactives.
Aucune reactivation ni conversion de compte n'est automatique.

Pour cette mise a jour PHP/Blade uniquement, utiliser le script de maintenance
AVANT le pull : il faut arreter les seuls services V2 pendant le changement de
code et conserver la revision preparee pour les controles de compatibilite.

```bash
sudo bash /var/www/cofrac2/tools/deploy/configure-production-runtime.sh \
    --maintenance --reload-shared-apache &&
sudo -H -u cofrac2-deploy git -C /var/www/cofrac2 pull --ff-only origin v2 &&
sudo bash /var/www/cofrac2/tools/deploy/configure-production-runtime.sh \
    --update-user-management &&
sudo bash /var/www/cofrac2/tools/deploy/configure-production-runtime.sh \
    --open --reload-shared-apache
```

Le mode cible verifie le `.env` inchange, les services et pools dedies, et une
liste exacte des fichiers PHP/Blade/tests du correctif. Il refuse notamment
tout changement de dependance, schema, route, assets ou configuration API.
Les permissions de lecture du runtime et les vues compilees sont actualisees,
puis le controle applicatif et documentaire est rejoue. La nouvelle revision
est tracee dans le marqueur prive avec son etat precedent. Le site reste
statique jusqu'au succes de `--open`. Aucun seeder, migration, import SQL,
renvoi de mail/SMS, modification de compte ou nouvelle copie documentaire.
En cas d'echec, conserver le diagnostic et ne pas reinitialiser la base.

### 14. Maintenance de l'ancien domaine, autorisation du 25 octobre

L'utilisateur demande une maintenance immediate. La page affiche uniquement
« Maintenance en cours », sans lien, annonce de nouvel espace, identifiants ou
aide au mot de passe. La future page de redirection sera preparee separement.
Les portails externes et l'envoi reel des emails V2 restent fermes ; cette
maintenance ne change aucune permission ou configuration de livraison.

Le paquet autonome contient uniquement :

- `configure-legacy-domain-maintenance.sh` ;
- `legacy-domain-maintenance.php` ;
- `legacy-domain-maintenance.html` ;
- leur manifeste `SHA256SUMS`.

Il peut etre envoye et execute depuis `/home/ubuntu` sans faire de pull dans la
V2 active. Aucun changement de son marqueur de revision n'est necessaire et le
mode `--update-user-management` n'est pas a rejouer pour cette operation.

```bash
cd /home/ubuntu/PAQUET_MAINTENANCE
sha256sum -c SHA256SUMS &&
sudo bash ./configure-legacy-domain-maintenance.sh \
    --activate --reload-shared-apache
```

Le script exige le serveur `ns365601`, les deux vhosts connus actives par leurs
liens habituels, les modules deja charges et une page de connexion HTTPS V2 en
HTTP 200. Il refuse les alias ou includes TLS non reconnus. Il conserve les
directives du certificat/TLS existant sans lancer Certbot, puis remplace seulement :

- `/etc/apache2/sites-available/cofrac.geniuscontrole.com.conf` ;
- `/etc/apache2/sites-available/cofrac.geniuscontrole.com-le-ssl.conf`.

Les originaux sont sauvegardes sous le repertoire root prive
`/var/lib/cofrac2-production/legacy-domain-maintenance/run-*`. La page statique
est installee dans `/var/www/cofrac-legacy-maintenance`, en lecture seule. Les
URL ordinaires de l'ancien domaine et de son alias `www`, y compris les liens
profonds, PHP, documents et alias administratifs, retournent HTTP 503 avec cette
page. Aucun ancien `.htaccess` n'est execute. Seuls les jetons ACME au nom strict
sont encore servis en texte depuis le webroot de renouvellement original ; le
script ne cree ni ne modifie aucun fichier dans ce webroot.

Apres configtest, seul un rechargement **gracieux** d'Apache partage est effectue.
Les controles comparent les autres configurations actives et les etats/PID des
services, verifient le meme PID Apache, les reponses 503 sans cache et le login
HTTPS V2 toujours en 200. Une erreur restaure les deux configurations precedentes
si elles n'ont pas subi de modification concurrente. Le script de retour arriere
refuse egalement d'ecraser des vhosts modifies apres l'activation.

```bash
sudo bash /var/lib/cofrac2-production/legacy-domain-maintenance/rollback.sh
```

Le seul texte visible est « Maintenance en cours ». Si la maintenance est deja
active, le paquet actualise permet de remplacer uniquement sa page, sans lien
vers la V2 ni redirection :

```bash
sha256sum -c SHA256SUMS &&
sudo bash ./configure-legacy-domain-maintenance.sh --update-page --no-reload
```

Cette commande verifie les empreintes existantes, sauvegarde l'ancienne page,
remplace le HTML et actualise l'empreinte du retour arriere sous le meme verrou.
Elle controle la page HTTPS 503 et le login V2, sans rechargement Apache, pull
du checkout V2 ou changement des acces. Sans maintenance active, elle refuse.
Utiliser alors d'abord le script d'activation deja installe sur le serveur.

Cette maintenance HTTP **n'est pas un gel transactionnel de la source** : les
workers, cron et autres domaines historiques, notamment `preprod`, ne sont pas
modifies. La collecte finale coherente et le differentiel documentaire restent
necessaires ; aucun import existant ne doit etre relance sur la V2 peuplee.

Validation : tests unitaires du rendu et fixture jetable avec vrais Apache/TLS,
refus sans consentement, echec de config/rechargement, chemins profonds, ACME,
certificats conserves, V2 intacte, retour arriere et modification concurrente.

### 15. Correctifs du compte rendu du 25 octobre

Cette release ne remplace pas Coffrac original. L'utilisateur a execute le retour
arriere de la section 14 : l'ancien domaine sert donc de nouveau la V1. Les
commandes de cette section ne remettent pas ce domaine en maintenance.

- « Suivi planning » propose les gerants internes actifs (role 0), pas les
  utilisateurs Planning. Une affectation ancienne reste lisible, sans conversion
  automatique des comptes ni reassignment silencieux.
- La categorie et les choix 25/50/100 lignes sont conserves par compte dans le
  navigateur. Les recherches personnelles et noms de clients ne sont pas stockes.
  Une URL avec filtres explicites reste prioritaire sur les preferences.
- L'ancienne categorie `unknown` devient « Dossiers supprimes ». La migration
  classe tous ses anciens dossiers en suppression logique, y compris sans fiche
  ou avec plusieurs fiches dont une sans etat connu. Elle conserve les donnees
  sources brutes et tous les marquages de facturation. Aucun DELETE physique.
  Les gerants/admins peuvent supprimer et restaurer, avec version et audit prives.
  Une fiche historique sans etat reprend en prise de RDV ; un dossier sans fiche
  exige de choisir une prestation. Les autres etats ne sont pas reinitialises.
- Les dossiers supprimes sortent des listes actives et des acces externes ; leurs
  documents et historiques restent consultables en interne. Les modifications,
  nouvelles reservations et facturations sont bloquees avant restauration.
- Filtres AJAX sur les listes dossiers, utilisateurs internes, organisations,
  prestations, mails, lots et dossiers d'un lot. Les modales et donnees JSON des
  lignes sont reinitialisees apres rafraichissement, sans rejouer de script HTML.
- La case CAPCEE d'un delegataire est desactivee par defaut. Seules les nouvelles
  validations de rapports Genius creent une intention de transmission du PDF deja
  depose. Aucun rattrapage automatique des anciennes archives. Les identifiants
  EMMY, objet et type doivent etre explicites ; jamais deduits de la reference du
  dossier/controle. Le suivi permet de les completer sans redeposer le PDF.
  La file/version existante est reutilisee ; un PDF et des metadonnees identiques
  reutilisent l'envoi existant. L'email beneficiaire est toujours desactive dans
  ce parcours automatique. Permissions, affectation, validation et environnement
  sont reverifies par le worker. API desactivee : intention locale seulement,
  aucun appel, debit, livraison ou replay de job externe.

Cette release comporte quatre migrations V2 ciblees et des assets reconstruits. **Ne pas
utiliser `--update-user-management`**, ne pas relancer le seeder ou l'import, et
ne pas recopier les documents. Le nouvel outil reste limite a la recette interne :
emails/portails fermes, SMS desactives/simules, CAPCEE desactive, Global+ TEST.

Sur le Mac, apres commit du code, construire sans le `.env` local :

```bash
bash tools/deploy/prepare-production-update.sh REVISION_COMPLETE_DU_RUNTIME_ACTUEL
```

Le paquet contient les assets et un manifeste lie aux revisions exacte ancienne
et nouvelle, sans secret, base, document ni dependance a installer sur le serveur.
Envoyer ce repertoire dans `/home/ubuntu`, puis sur `ns365601` :

```bash
sudo bash /var/www/cofrac2/tools/deploy/configure-production-runtime.sh \
    --maintenance --reload-shared-apache &&
sudo -H -u cofrac2-deploy git -C /var/www/cofrac2 pull --ff-only origin v2 &&
sudo bash /var/www/cofrac2/tools/deploy/update-production-release.sh \
    --apply /home/ubuntu/PAQUET_ASSETS SHA256_DU_MANIFESTE &&
sudo bash /var/www/cofrac2/tools/deploy/configure-production-runtime.sh \
    --open --reload-shared-apache
```

L'updater refuse un service V2 actif, un `.env` modifie, des dependances ou des
migrations inattendues, une autre revision et toute configuration PHP/service
dediee differente. Il sauvegarde la base V2 avec le seul compte SQL V2 limite,
le code precedent, les assets et le `.env` dans un repertoire root prive
`/var/lib/cofrac2-production/release-*`. Il ne lit pas le SQL Coffrac original.
Seules les migrations ciblees encore manquantes sont appliquees, sans seeder, puis les
caches et assets sont prepares et la revision runtime avance apres controles.
La configuration partagee et les processus existants sont compares avant/apres.
Seul `--open` relance les trois services dedies et recharge Apache gracieusement.

En cas d'echec, **la V2 reste en maintenance**. Ne pas lancer de `migrate:fresh`,
rollback automatique, restauration SQL ou reimport. Conserver le diagnostic
prive pour une reprise ciblee. Le retour arriere de l'ancien domaine (section 14)
n'annule pas une release V2 et ne doit pas etre utilise pour la mettre a jour.

La fixture jetable teste MySQL reel, sauvegarde et restauration de controle dans
une autre base jetable, les migrations ciblees depuis l'ancien schema, les refus,
une panne de migration suivie d'une reprise, les assets, HTTPS, worker et Reverb.
Elle verifie les comptes et les fichiers source inchanges. Le durcissement
systemd du vrai serveur et les livraisons d'API reelles restent des controles
distincts ; aucun acces ou envoi externe n'est active par cette release.

### Documents jusqu'a 1 Go

Les documents natifs des dossiers (equipe, clients et delegataires) et des RDV
de lots acceptent **1 Go par fichier**, soit 1 073 741 824 octets (1 024 Mio).
Les formats autorises, controles MIME/extension et droits de partage restent
inchanges. Les contrats d'upload des API Coffrac mobile et CAPCEE conservent leurs
propres plafonds ; un rapport stocke localement de plus de 35 000 000 octets ne
peut pas etre transmis a CAPCEE.

Le pool FPM dedie et le seul vhost HTTPS Cofrac2 sont mis a jour par le parcours
de release ci-dessus : `upload_max_filesize=1024M`, `post_max_size=1100M`,
`LimitRequestBody=1153433600`, `max_input_time=3600` et delai FPM/proxy de 3900 s.
Le stockage reste en flux et `memory_limit` reste a 256M. Ne pas modifier le
`php.ini` global, le pool Coffrac original ou les vhosts des autres applications.
La configuration FPM precedente est verifiee depuis la revision preparee,
sauvegardee et restauree si la release echoue ; les services restent arretes
jusqu'a `--open`. Le rechargement Apache applique ensuite le vhost V2 actualise.

Sur le CT de demonstration, `update-demo.sh` sauvegarde et met a jour le seul
pool `techcalendar-v2-demo` et le vhost TechCalendar : corps a 1100m et delais
FastCGI a 3900s, sans changer les autres pools ou les politiques de securite.
Prevoir environ 2 Go temporaires par transfert en cours (fichier temporaire PHP
et copie privee), en plus de la reserve normale du disque ; Nginx peut aussi
mettre le corps en tampon disque. Une connexion interrompue oblige a recommencer
le transfert : ce changement n'ajoute pas de protocole d'upload reprenable.

Les tests utilisent des fichiers de petite taille dont la taille declaree est
simulee pour verifier le seuil exact et son depassement d'un octet. La fixture
`tools/deploy/tests/check-large-document-upload.sh` teste egalement un vrai corps
multipart de 1 Gio a travers Apache/FPM en conteneur jetable sans reseau externe,
ainsi que son depassement d'un octet, avec les deux configurations du depot.
Un essai d'un gros PDF sur le serveur reste necessaire apres deploiement pour
valider les limites effectives (y compris un eventuel proxy intermediaire).

### Correctifs metier et ergonomie du 26 octobre

Le meme parcours de release applique egalement les correctifs suivants :

- Acces Rapport Genius propose par defaut aux delegataires ; les clients voient
  par defaut leurs dossiers attribues sauf les dossiers supprimes. Les categories
  restent administrables par type et par organisation. Les documents et commentaires
  restent soumis a leur audience et aux permissions du compte. Les ajouts externes
  sont limites a la non-conformite, sans ouvrir les autres modifications.
- Acces Planning pour les gerants, avec une seule entree Dossiers dans le menu.
- Nom automatique des visites techniques et rapports, suffixe beneficiaire pour
  les documents libres et fiche deduite lorsqu'une seule prestation est presente.
  Le rapport visible du client conduit a Rapport Genius ; un rapport interne va
  au Controle RT. L'avis reste independant et alimente la satisfaction du lot.
- Changement manuel de l'etat d'une fiche sans motif ni document obligatoire,
  avec version et audit automatique. RDV, pieces, avis et facturation sont gardes.
- Changement de prestation en AJAX, sous reserve des controles existants sur les
  fiches deja rapportees/facturees. Aucun rendez-vous n'est recree silencieusement.
- Adresse corrigeable dans une modale avec autocompletion Mapbox ; Valider recalcule
  le point geographique utilise pour la carte et les prises/replacements de RDV.
- Recherche sur l'adresse complete, filtres de dates/departement/Corse/DOM-TOM/SAV,
  listes recherchables et filtre multi-prestations. Les exports suivent les filtres.
- Tableaux plus lisibles : adresses nettoyees a l'affichage et en gras, caracteres
  agrandis, telephones francais normalises sans modifier la donnee source.
- Prise de RDV avec recapitulatif du dossier selectionne ; replacement centre sur
  le seul rendez-vous concerne, sans liste des autres demandes a placer.
- Modale d'email depuis le dossier, modele ou texte libre, sauts de ligne conserves,
  modeles existants actives. En V2, l'expediteur est le contact configure et non
  noreply, y compris pour les notifications ; le verrou de livraison reste intact.
- Parametres a cles contenant des points enregistres correctement, secrets vides
  conserves et jamais reaffiches dans l'ancien formulaire lors d'une erreur.
- Favicon Genius commun aux espaces internes, externes et pages de connexion ;
  fichier ICO multiresolution pour les pages utilisant le choix par defaut du navigateur.
- Section SMS masquee lorsqu'elle n'est pas configuree ; cette release conserve
  les envois desactives/simules et ne modifie aucun secret ou fournisseur.

Les outils de reprise des utilisateurs TechCalendar sont versionnes, mais ne sont
jamais executes par cette release. La fusion deja validee et les mots de passe
existants sont conserves. Ne pas relancer de collecte/import, seeder ou dump source.

Le paquet est lie a `RUNTIME-PREPARED.json`, pas simplement au HEAD du checkout.
Lire uniquement son champ `revision` pour choisir la base du manifeste, puis
verifier les empreintes et les revisions avant de fermer la V2. L'updater refuse
tout changement de dependances ; seules les quatre migrations autorisees peuvent
etre appliquees. Le favicon et les trois outils de collecte font partie du perimetre
autorise, sans droit d'execution automatique des collecteurs.

Les modeles de mails actifs sont du contenu editable, pas une autorisation de
livraison. Le controle runtime les accepte avant et apres la migration
d'activation. En recette, il conserve le repli `.env` `MAIL_MAILER=log` et le verrou
effectif strict `MAIL_DELIVERY_ENABLED=false`, ainsi que les controles distincts du super-admin,
des portails externes et des historiques SMS/CAPCEE. Les comptes externes deja
actives sont conserves et controles avec les memes regles que l'application :
role externe sans administration, compte non supprime et organisation active de
type client/delegataire. Le controle ne cree ni n'active aucun compte et ne change
aucune permission ; son rapport indique le nombre de comptes externes actifs.
Ne pas desactiver les modeles,
supprimer des historiques ou modifier les comptes pour contourner un controle.

Le transport mail effectif peut etre SMTP si ce choix a ete enregistre dans les
parametres. Cela ne constitue pas une autorisation d'envoi : en recette le controle
exige `mail.delivery_enabled === false` et le garde-fou applicatif bloque
les transports par defaut et personnalises. Apres l'activation explicite decrite
plus bas, les deploiements conservent true/smtp ; toute divergence est refusee.
Ne pas effacer la configuration SMTP pour faire passer un deploiement.

Un lanceur de correctif peut executer le `production-runtime.php` d'une revision
Git explicitement epinglee via l'entree standard de `php8.4 -- --check`, sous le
seul compte `cofrac2-app`. Les controles restent identiques a ceux du script
installe (configuration, droits, base et documents) ; aucun service ni checkout
n'est modifie. Les modes preparation et sonde de queue restent interdits par
l'entree standard. Cette verification permet de valider une correction du controle
avant de demander la maintenance, sans contourner l'ancien controle ni modifier
les parametres pour le satisfaire.

L'affichage detail des dossiers utilise un seul corps de commentaire : deux lignes
visibles et un bouton Afficher plus uniquement si la hauteur reelle les depasse.
Le texte reste lisible sans JavaScript ; le formatage passe par le meme nettoyage
existant. Les rapports natifs et archives affichent leur avis en lecture seule
pres du nom (visage satisfait/non satisfait, tiret pour inaccessible). Les valeurs
historiques inconnues ne sont pas interpretees comme un avis positif ou negatif.
Ces changements ne modifient ni les audiences, ni les avis stockes, ni les lots.

Les categories externes ne sont plus forcees apres lecture des reglages : une
selection enregistree par type est respectee exactement ; la selection personnalisee
d'une organisation remplace celle de son type. Une liste vide bloque tous les dossiers,
y compris les liens directs, fichiers et commentaires. Sans reglage enregistre, les
clients gardent toutes les categories sauf supprimees et les delegataires gardent le
catalogue initial incluant Rapport Genius. Les reglages existants ne sont ni ecrases
ni reinitialises par une migration. Les permissions par compte et les trois audiences
restent independantes ; l'ecriture externe reste limitee a la non-conformite.

La selection des techniciens dans Les RDV ne contient que les comptes internes
actifs, pour les gerants comme pour le planning. Les affectations historiques et
les noms des techniciens desactives sur les anciens rendez-vous sont conserves.
Les listes de gestion des utilisateurs affichent les comptes desactives avec
une ligne grisee, un nom barre et un badge distinct, y compris apres filtrage AJAX.
Les actions de restauration/suppression et les filtres de statut restent inchanges.

Le marquage comptable conserve sa date serveur dans dossier_billings.marked_at ;
la date n'est pas redemandee ni reecrite lors d'un changement d'etat. Elle est
visible pres du badge en haut de fiche et dans le suivi de facturation, sans
deplier l'historique. L'export Excel ajoute Date du passage en facture (colonne Q).
Pour plusieurs marquages historiques, la premiere date connue est retenue ; une
date Coffrac absente reste inconnue (cellule vide), sans reprise de updated_at
ou d'une date d'import. Aucune migration ni reprise de donnees n'est necessaire.

Les nouveaux rapports deposes dans un dossier sont nommes Rapport de controle -
reference du controle, sans suffixe beneficiaire. Le nom est borne a 190 caracteres,
mais la reference complete reste conservee dans control_reference. Les documents
libres et visites techniques gardent leur suffixe beneficiaire. Aucun ancien
document n'est renomme, et ni les audiences ni les transitions ne sont modifiees.

La liste des dossiers distingue les criteres principaux (recherche, organisation,
fiches multiples), les filtres complementaires groupes par lieu/periode/suivi,
et les options du tableau. Le panneau complementaire s'ouvre sur un lien deja
filtre ; les pastilles permettent de retirer un seul critere, sans perdre les
autres ni le tri. Les parametres et contrats GET/JSON/Excel restent inchanges.
Le champ all_columns est associe au formulaire par son attribut form depuis la
barre du tableau ; les mises a jour AJAX remplacent aussi ses options de lecture.
Les preferences locales restent limitees a la categorie et a la pagination,
sans stocker de recherche ou d'identite client. Les filtres fonctionnent aussi
sans JavaScript avec le bouton de soumission de secours.

Un rapport peut aussi etre depose pour corriger une fiche deja en Rapport Genius,
avec les droits de validation d'un gerant. Les memes automatismes restent appliques :
partage client vers Rapport Genius, prive vers Controle RT, avis projete dans le lot.
Le choix d'une prestation unique est automatique et n'est jamais un select obligatoire
masque invalide. En l'absence de prestation eligible, le formulaire explique le blocage
avant tout transfert ; les choix multi-prestations restent visibles et valides.

Le retrait d'une piece de controle est une suppression logique reservee aux validateurs.
Le fichier prive, ses metadonnees, les references et la trace restent conserves ; ni
l'etat, ni l'avis, ni les resultats de lot, ni le marquage/date de facturation ne sont
reinitialises. Le document retire n'est plus liste ou telechargeable dans les espaces
actifs. Un suivi CAPCEE existant continue d'interdire ce retrait. Les erreurs sont
rouvertes dans leur propre dialogue de suppression, et non dans l'ajout de document.
Aucune migration, reprise de donnees ou activation d'envoi n'est necessaire.

Dans la prise de RDV, propositions et rendez-vous places partagent l'infobulle
des trajets, avec le nom complet du technicien. Les voisins sont limites aux
vrais RDV du meme technicien et du meme jour. Le calcul des distances d'un RDV
place est differe au survol/focus, annule a la sortie et mis en cache en memoire
pour 15 minutes (128 trajets maximum), sans calcul supplementaire au chargement.
Les donnees de propositions deja calculees restent reutilisees ; coordonnees ou
distances absentes sont indiquees indisponibles, et les estimations sont libellees.

Le changement manuel d'etat ne contient que le selecteur et le bouton d'enregistrement,
sans texte d'aide ni choix de partage. Son audit reste dans l'historique interne,
hors des commentaires, et continue d'alimenter la colonne Modifie le. Les anciens
parametres de partage encore soumis par un onglet ouvert sont ignores. L'acces
client/delegataire reste gere par les categories autorisees de l'organisation ;
la confidentialite des documents/commentaires n'est pas modifiee. Aucun historique
anterieur n'est requalifie et aucune migration n'est necessaire.

La pagination des dossiers occupe toute la largeur du pied de tableau. Le choix
25/50/100 dossiers par page y est unique, y compris sans resultat ou sur une seule
page ; il conserve la preference locale existante et les filtres en AJAX.
Le filtre multiple Suivi planning est reserve a RDV visite et propose les gerants
internes actifs eligibles a l'affectation. Il s'applique aussi au tri, a la pagination
et a l'export Excel, sans melanger les fiches techniques selectionnees. Quitter cette
categorie retire le critere, meme sur un lien direct sans JavaScript ; le retour
arriere restaure les choix. Les autres compteurs correspondent a leurs liens sans
ce filtre specifique. Aucun droit, dossier, utilisateur ou reglage d'envoi ne change.

L'espace technicien presente une liste journaliere mobile avec selection de date,
appel, itineraire et acces direct aux documents de chaque intervention. Le calendrier
et les trajets restent disponibles, mais le calendrier est initialise a l'ouverture
sur mobile. Les statistiques de route utilisent les calculs deja enregistres.

Les nouvelles routes tech.appointments.show et tech.documents.download exigent une
affectation au technicien actif (ou l'administration), une intervention non retiree
et un dossier non supprime. Le controle est refait a chaque ouverture/telechargement,
y compris apres reaffectation. La capacite viewDocuments est distincte de viewAny,
view, update et des actions de partage : aucun acces de gestion n'est accorde aux
techniciens. Les audiences client/delegataire restent inchangees. Les fichiers
natifs, collectes et de lots sont lus sur leur stockage prive existant, sans copie,
sans appel au connecteur Coffrac et sans contenu de fichier charge dans le listing.
La recherche et les paginations sont cote serveur. Sur mobile, les pieces s'ouvrent
dans le lecteur du navigateur ; l'apercu integre reste disponible sur ordinateur.
Aucune migration, seeder, modification de compte ou activation d'envoi n'est requise.

### Parametres Super-Admin Et Diagnostics

La page Parametres utilise des lignes compactes, une recherche par libelle/cle/env
et des filtres par section, source BDD, configuration serveur, valeur par defaut ou
valeur non renseignee. Une valeur 0/false n'est pas consideree comme absente. Les
champs non modifies ne deviennent pas des overrides BDD lors d'un enregistrement
avec JavaScript ; les secrets vides restent conserves et ne sont jamais renvoyes
dans le HTML ni dans les anciennes saisies apres validation. Les filtres ne retirent
pas les champs modifies du formulaire. Le chargement des valeurs est groupe.

POST admin.settings.diagnostics est reserve au super-admin, protege par CSRF et
limite a 20 appels/minute. Les tests sont manuels, sequentiels et portent sur les
valeurs deja enregistrees. SQL : SELECT 1 ; cache : lecture seulement ; mail :
connexion TLS/SMTP et AUTH sur le transport par defaut ou un expediteur actif,
sans MAIL FROM/RCPT TO/DATA. Un serveur sans AUTH n'est pas annonce authentifie.
Les connexions SMTP sont bloquees dans la demo et la simulation isolee.

Mapbox : GET /tokens/v2 (TokenValid requis) ; OpenAI : GET /v1/models, sans
generation ; SMSFactor : GET /credits, sans envoi ni debit ; Global+ et CAPCEE :
authentification seule, sans conservation du token de diagnostic ni envoi metier.
Un connecteur CAPCEE/SMSFactor desactive n'est pas active pour le test. Les tests
HTTP n'acceptent aucune destination fournie par le navigateur, refusent les
redirections, verifient TLS et ont des delais connexion/total de 3/8 secondes.
Le SMTP utilise un transport jetable, TLS obligatoire avant AUTH et timeout de
5 secondes par operation. Les erreurs sont expurgees : aucun corps distant, token,
mot de passe ou exception brute n'est renvoye. Un succes ne garantit ni livraison
email, quota IA, ni autorisations metier de tous les endpoints du fournisseur.

References des sondes en lecture seule :
- https://docs.mapbox.com/api/accounts/tokens/#retrieve-a-token
- https://developers.openai.com/api/reference/resources/models/methods/list
- https://dev.smsfactor.com/en/api/sms/account/credits

### Chevauchements Et Placement Force

En V2, la reservation et l'edition/reaffectation utilisent le meme controle de
creneau : chaque RDV en chevauchement doit etre a la meme adresse normalisee ou
a une distance GPS strictement inferieure a 1 km a vol d'oiseau (Haversine, sans
appel Mapbox). Les coordonnees nulles, non finies, hors plage ou 0/0 ne prouvent
pas une proximite. Sans GPS, une adresse identique doit au moins contenir une
partie textuelle et numerique ; une ville ou un libelle vide/non renseigne ne
suffit pas. Les bornes temporelles sont ouvertes : fin = debut n'est pas un
chevauchement. Tous les chevauchements sont controles, pas seulement le premier.
Les rendez-vous supprimes et le RDV en cours de replacement sont exclus.

Le bouton Placer le dossier ici permet de reprendre le creneau/technicien d'un
RDV deja affiche pour le dossier actuellement selectionne, sans modifier le RDV
existant. Les propositions automatiques restent prudentes ; un placement dans
un creneau existant se fait par ce bouton ou en ajustant le creneau choisi.

Forcer le placement ouvre une boite de confirmation native avec recapitulatif,
focus initial sur Annuler et case obligatoire. L'annulation/Echap ne cree aucune
requete de placement ; chaque tentative demande une nouvelle confirmation.
L'API requiert force_placement=true ET force_confirmed accepte. Seuls les acteurs
de planning deja autorises peuvent le demander ; l'ancien workflow connecteur ne
l'accepte pas. Le forçage contourne les conflits de planning et absences, mais
jamais les habilitations, un technicien supprime, les donnees obligatoires, les
acces dossier, les protections de statut ou une prestation deja planifiee.

Le technicien est verrouille dans la transaction avant de lire les chevauchements
et absences. Un placement force ajoute obligatoirement une activite interne
appointment_forced : auteur, date de confirmation, creneau, technicien, IDs des
RDV/absences presents. Si l'historique echoue, le placement entier est annule.
Aucune migration, suppression, modification des identifiants ou activation des
envois n'est necessaire. SMS et autres modes de livraison restent inchanges.

### Pagination legere et changement de categorie immediat

Dans Les dossiers, le selecteur Dossiers par page est place a cote de Toutes les
colonnes, dans la barre du tableau. Il propose 10, 25, 50 et 100 ; 10 est le
nouveau defaut. Une preference deja enregistree reste respectee. Le selecteur est
associe au formulaire GET meme sans JavaScript, sans champ cache per_page duplique.

Le serveur conserve une pagination SQL bornee et ne charge que les dossiers de
la page demandee avec leurs relations. Aucun prechargement des autres pages ni
stockage de dossiers dans le navigateur n'est ajoute. Lorsqu'une navigation AJAX
ne change que la page, le nombre de lignes, le tri ou les colonnes, le navigateur
peut demander X-Dossier-Categories: unchanged : le serveur omet alors le calcul
et le HTML des compteurs, sans changer les autorisations ni le filtrage SQL.
Un changement de filtre/categorie et une modification de suivi planning
rafraichissent les compteurs. Les liens de categories gardent les criteres courants,
y compris lorsqu'on les ouvre dans un nouvel onglet.

La categorie selectionnee et l'indicateur de chargement reagissent au clic, avant
la reponse. Un squelette accessible remplace temporairement le tableau ; il respecte
la preference de reduction des animations. Les reponses depassees sont ignorees.
Sur erreur reseau, l'ancien tableau et sa categorie sont restaures, avec un bouton
Reessayer. Les preferences et l'historique ne sont valides qu'apres une reponse reussie.

Le diagnostic SMTP confirme la connexion et l'authentification sans commande
MAIL FROM, RCPT TO ou DATA. Son resultat distingue desormais cette connexion du
verrou de livraison reelle : SMTP peut etre valide alors que MAIL_DELIVERY_ENABLED
reste false. Cette release ne l'active pas et n'envoie aucun message de test.

### Autorisation explicite des emails reels, SMS toujours simules

L'activation mail est distincte du choix d'un transport SMTP dans les parametres.
Une nouvelle preparation reste sans livraison ; les scripts d'import et de
creation de base gardent ce comportement. L'activation est une operation root
explicite sur ns365601 :

```bash
sudo bash /var/www/cofrac2/tools/deploy/enable-production-mail.sh --enable-real-mail
```

Installer d'abord la revision contenant ce script et les nouveaux controles runtime.
Le site doit etre ouvert et sa preparation correspondre au code et a l'empreinte du
.env. L'operation verifie le transport SMTP enregistre, le verrou effectif, la base
V2 et les protections SMS/CAPCEE. Elle lit seulement des compteurs de jobs, jamais
leurs payloads, et refuse si une file contient un job, y compris differe/reserve ou
sur une autre queue. Aucune file n'est purgee et aucun job echoue n'est rejoue.

Apres sauvegarde privee du .env, du marqueur et du cache, une courte maintenance
arrete uniquement les services V2. Une seconde inspection de la file est effectuee
avec le runtime arrete. Seules deux cles changent : MAIL_MAILER=smtp et
MAIL_DELIVERY_ENABLED=true. Les secrets et tous les autres reglages, en particulier
SMSFACTOR_ENABLED=false, SMSFACTOR_MODE=simulate et CAPCEE_ENABLED=false, restent
identiques. L'empreinte env_sha256 de RUNTIME-PREPARED.json est mise a jour, avec une
entree mail_delivery_changes qui trace l'autorisation. Les caches sont reconstruits,
les modes verifies dans un nouveau processus, puis la V2 est rouverte et controlee.

Un echec apres changement de configuration restaure les sauvegardes et tente une
reouverture uniquement apres validation du mode precedent. Un second lancement sur
un site deja active est sans effet. Aucun email de test n'est envoye ; la sonde de
queue reste le job interne sans appel externe habituel. Les anciennes activites
mail_simulated ne sont jamais converties en jobs.

Les mises a jour suivantes acceptent et conservent le mode mail approuve : soit
false/log pour la recette, soit true/smtp pour la livraison reelle. Le controle de
l'empreinte du .env reste obligatoire, et une divergence avec la configuration
effective est refusee. Les rapports separent mail_delivery_enabled,
sms_delivery_enabled et capcee_delivery_enabled pour ne pas confondre les canaux.
Ne pas modifier le .env a la main sans mettre a jour la preparation par cette
operation : un simple changement manuel serait refuse par le prochain deploiement.

### Domaine historique sur la meme V2 (27 octobre 2026)

Apres installation de la release et reouverture de la V2 :

```bash
sudo bash /var/www/cofrac2/tools/deploy/configure-production-domains.sh \
  --activate --reload-shared-apache
```

`cofrac.geniuscontrole.com` reste dans la barre d'adresse et devient l'adresse
principale. `cofrac2.geniuscontrole.com` continue a servir directement la meme
application : `/var/www/cofrac2/public`, socket `/run/cofrac2/php-fpm.sock`, base
`cofrac2production`, documents et services V2 existants. Aucune copie ou fusion de
base n'est realisee. La fermeture future de cofrac2 n'est PAS automatique.

Le script exige les deux vhosts historiques connus encore en maintenance tracee,
des services V2 actifs et un certificat historique valide (controle HTTPS local
avec verification TLS, sans `-k`). Il reutilise ce certificat sans modifier les
cles ni appeler certbot. La route HTTP du challenge ACME historique reste servie
depuis son emplacement existant. Le code, la base, les documents et les processus
de l'ancienne application restent inchanges ; seuls ses vhosts cessent de servir
la maintenance pour servir la V2.

Une courte maintenance de la V2 permet de sauvegarder la configuration puis de
changer seulement `APP_URL`, `VITE_REVERB_HOST` et `REVERB_ALLOWED_ORIGINS`. Le
transport serveur Reverb reste en boucle locale. Les origines autorisees sont
exactement les deux domaines, jamais `*`. Le cache est reconstruit et l'empreinte
de `RUNTIME-PREPARED.json` actualisee. Les modes mail/SMS, les secrets et les droits
ne changent pas. Aucun email de test, job metier, import ou migration n'est lance.

Les cookies restent isoles par hote, sans les etendre a `.geniuscontrole.com`.
Une reconnexion est donc possible sur l'adresse historique, avec les memes comptes.
Les liens generes hors requete, notamment les liens de mot de passe oublie, utilisent
desormais le domaine historique.

`PRODUCTION-DOMAINS.json` conserve la preparation privee des vhosts ouverts et en
maintenance. Les futurs `--maintenance`/`--open` concernent les DEUX domaines ; ils
ne reactivent jamais l'ancien PHP. Une modification du modele Apache ou des vhosts
approuves est refusee plutot qu'ecrasee silencieusement. Un nouvel accord de
configuration est alors necessaire.

Retour cible sur la meme revision, sans annuler les donnees saisies depuis :

```bash
sudo bash /var/www/cofrac2/tools/deploy/configure-production-domains.sh \
  --rollback --reload-shared-apache
```

Ce retour remet le domaine historique en maintenance statique et laisse la V2
ouverte sur cofrac2. Ne PAS utiliser l'ancien `legacy-domain-maintenance/rollback.sh` :
il concerne les vhosts V1, pas cette bascule. Si une release ulterieure est installee
ou si la configuration a change, le retour cible est refuse et doit etre prepare.

Les tests jetables `check-production-domains.sh` couvrent les deux acces HTTPS,
WebSocket, ACME, les refus de fichiers prives, la conservation des modes d'envoi,
la maintenance/reouverture commune et la restauration apres echec du cache.

### Comptage commun des dossiers en prise de RDV (27 octobre 2026)

La V2 utilise le statut de la prestation comme source de verite, sans cache ni
recopie depuis un connecteur. Le badge « Prendre un RDV » compte les dossiers
distincts ayant une prestation en « PRISE DE RDV », comme la categorie de dossiers
sans filtre supplementaire. Les lignes de lots non encore creees en dossier sont
traitees dans leur onglet dedie et ne gonflent pas ce badge.

La liste principale de prise de RDV conserve une ligne par prestation. Elle
affiche explicitement les deux unites (dossiers et prestations). Une prestation
remise en prise de RDV avec un rendez-vous planifie, futur ou passe, reste visible
dans cette meme liste avec « Replacer le RDV ». L'action reutilise le rendez-vous
existant : l'API de nouvelle reservation refuse toujours un doublon. Les anciens
rendez-vous et le changement de statut manuel restent conserves sans mutation
automatique ni suppression de preuve.

Le retour sur l'onglet actualise la liste en lecture seule, sans geocoder tout le
backlog et sans appel aux connecteurs, en conservant recherche et pagination.
Les erreurs reseau conservent la liste existante ; les reponses obsoletes sont
ignorees. Aucun traitement de reprise SQL ou migration n'est necessaire.

### Echec SMTP des liens de reinitialisation

Les formulaires public, admin/gerant et l'API mobile utilisent le meme service
`PasswordResetLinkSender`. Un refus SMTP (identifiants, droit d'expedition ou
indisponibilite) ne remonte plus en erreur 500 : retour avec erreur formulaire,
ou HTTP 503 mobile, sans annoncer a tort un lien envoye. Seuls les echecs de
transport sont interceptes ; les erreurs applicatives restent diagnostiquables.
Les logs de ce service contiennent une categorie et un code SMTP controle,
jamais le message distant, le destinataire, le token ou les secrets.

Le broker Laravel conserve ses autorisations, ses jetons et son delai entre
demandes, y compris apres echec : aucune suppression de token ni reprise d'envoi.
Ce traitement ne corrige pas des identifiants SMTP invalides. Le mot de passe du
compte SMTP doit etre saisi uniquement dans les parametres, puis verifie avec
le diagnostic du transport par defaut (EHLO/STARTTLS/AUTH, sans email).
Un succes de ce diagnostic ne prouve pas les droits Send As ni la delivrabilite.
Les modes mail/SMS et les parametres d'authentification ne sont pas modifies
par cette release. Les SMS restent simules/desactives.

### Configuration mail unique en V2

Tous les envois V2 utilisent le transport et l'adresse `From email` definis dans
les Parametres. Le choix et la gestion d'expediteur des modeles sont retires en V2,
y compris dans les diagnostics SMTP. Le mode historique reste disponible hors V2.
Les anciens expediteurs et leurs liens en base sont conserves pour l'historique,
mais ne determinent plus le transport, l'identite ni la disponibilite d'un modele
actif. Aucun effacement, migration ou changement de mot de passe SMTP.

`MailTemplateMailable::send` ignore aussi les choix d'expediteur deja serialises
dans les messages en attente. Les parametres mail sont relus avant chaque job V2
et les transports sont oublies s'ils ont change, sans redemarrage manuel requis
apres une modification des Parametres. La simulation, les verrous de livraison
et la configuration SMS restent inchanges. Les e-mails deja en echec ne sont
ni purges ni rejoues par le deploiement.

### Commentaire et rappel des problemes RDV

Les formulaires du dossier, de prise de RDV (dossier non place ou rendez-vous
place) et de suivi planning utilisent les memes trois portees : interne,
client uniquement par defaut, ou client et delegataire. Les autorisations de
consultation du dossier et des commentaires restent indispensables. Un rappel
est conserve dans le commentaire avec la meme portee et dans l'historique
interne ; ce dernier n'est jamais partage par cette action.

La date de rappel est proposee pour tous les motifs V2, sans perte a chaque
changement de motif. Elle est facultative hors demande de rappel ; ce motif
conserve une date et une heure obligatoires. Une heure seule est refusee.
Il s'agit d'une echeance enregistree, sans notification ni envoi automatique.
A l'ouverture d'un autre dossier, les champs repartent vides et la portee
revient a client uniquement. Aucun changement du contrat des connecteurs V1.

### Emails automatiques personnalises en francais

Les notifications natives de reinitialisation et de verification utilisent des
vues propres au projet sous `resources/views/emails/auth`, sans modifier vendor.
Le lien, le jeton, la duree du broker et la signature de verification restent
ceux de Laravel. Les textes, boutons, instructions de secours et pieds de page
sont en francais, meme avec une locale de serveur anglaise. Le gabarit commun
HTML/texte et celui des notifications sont personnalises pour l'espace Cofrac,
avec le logo Genius Controle sur HTML. Les modeles metier en base restent
personnalisables : leur contenu n'est ni remplace ni traduit automatiquement.

Le deploiement preserve les parametres SMTP enregistres, notamment le compte et
le From autorises en .fr, et les modes mail/SMS. Aucun email de test ni reprise
de message echoue n'est effectue. Le diagnostic SMTP precise que le droit
d'expedition et la livraison ne sont pas testes par une simple authentification.

### Pages d'erreur et retours Beta

Les erreurs HTML Laravel hors debug ont une page Cofrac autonome, sans Vite,
requete SQL ni layout metier. Le code HTTP, les erreurs JSON et les en-tetes
comme Retry-After restent preserves. Le bouton « Envoyer au developpeur »
necessite un clic et un diagnostic chiffre, authentifie et valable 30 minutes.
Les 404 font exception : elles conservent les boutons de connexion et de retour
a l'espace, mais aucun bouton de signalement, reference ou jeton de diagnostic
n'est genere. Le serveur refuse aussi les anciens jetons de signalement 404
encore ouverts. Les autres erreurs et le formulaire Beta restent disponibles.
Son endpoint ne depend pas des sessions ou du middleware SQL, pour permettre
le signalement d'une panne de base. Les pages statiques de maintenance Apache
et les pannes empechant tout demarrage de PHP/Laravel restent hors de ce circuit.

Le bouton fixe Beta est propose aux comptes connectes, techniciens et portails
compris. Il ouvre un formulaire bug/amelioration avec au maximum 3 captures
PNG/JPEG/WebP de 4 Mio chacune et 6000 pixels de cote. Les fichiers sont valides
cote serveur, renommes, stockes en prive hors du disque servi par HTTP, jamais
publies. Les mails partent uniquement vers contact@lucas-dinnichert.fr avec les
reglages SMTP globaux existants, pas avec une adresse fournie par le navigateur.
Le transport jetable limite son attente reseau a 10 secondes sans changer les
parametres en base ou le transport des autres emails.

Les diagnostics automatiques contiennent une reference UUID, le code HTTP,
la route sous forme de patron, les identifiants metier numeriques reconnus,
l'heure, le type d'exception et des emplacements de code relatifs. Ni message
brut d'exception, SQL, arguments de pile, contenu POST, cookies, parametres URL
ou jeton de reinitialisation. Le formulaire Beta ajoute le texte et les captures
choisis, l'identite du compte, le navigateur et les dimensions d'ecran ; un
avertissement invite a ne pas joindre d'informations sensibles.

Pour les pages d'erreur, l'identifiant, le nom et l'email du compte deja charge
dans le guard web sont figes dans le diagnostic chiffre. Aucune recherche SQL,
relation ou lecture de session supplementaire n'est declenchee ; un visiteur
non authentifie reste anonyme, meme s'il a saisi un email dans un formulaire.
Le signalement conserve cette identite apres deconnexion et ignore les champs
d'identite ajoutes par le navigateur. L'utilisateur est informe avant l'envoi.

Un POST /login depuis une session externe deja ouverte doit etre redirige par
le middleware guest, pas refuse par RestrictExternalAccounts. La route porte
le nom stable login.store, meme avec route:cache. Les routes exactes login et
mot de passe sont autorisees jusqu'au middleware guest ; les comptes desactives,
les pages internes et le changement de mot de passe obligatoire restent proteges.

Les recus sont conserves dans storage/app/support-reports, repertoires en 0700
et fichiers en 0600, sans migration. Un verrou et la reference empechent les
clics doubles/reessais identiques de declencher plusieurs envois normaux.
Un refus SMTP conserve le rapport et les captures, annonce l'echec et permet
un nouvel essai explicite. Les captures sont supprimees localement apres
acceptation SMTP. Un mode desactive/simulation est annonce comme tel et n'est
jamais rejoue automatiquement apres activation. Aucun email n'est envoye par
le simple affichage d'une page d'erreur, ni par le deploiement.

Limites : 10 tentatives par heure/compte Beta, 5 par heure/IP pour les erreurs
publiques et 50 par heure au total pour celles-ci, via le cache fichier (pas SQL).
La commande support:prune efface uniquement les rapports de plus de 30 jours ;
elle est planifiee a 03:30 via le scheduler existant, sans changer les services.
Ne pas purger ni rejouer les jobs mail existants pour activer cette fonctionnalite.

### Droits externes et depot reserve aux clients

La gestion individuelle des droits est conservee. Le profil client ouvre la
creation en prise de RDV, la lecture des pieces et commentaires partages, les
commentaires en non-conformite, les depots libres et les lots attribues. Le
profil delegataire ouvre les lectures de documents, commentaires et lots ;
creation, ajout de commentaires et depots sont desactives par defaut.

Le depot de documents et justificatifs est reserve aux clients, dans les etats
autorises par leurs categories. Cette limite est controlee cote serveur meme
avec d'anciens droits de depot encore a true ou un formulaire administrateur
obsolete : les deux droits de depot d'un delegataire sont remis a false a
l'enregistrement. Les cases correspondantes ne sont pas proposees aux
delegataires. Les clients conservent des droits de depot revocables ; pour
interdire tout depot, decocher documents ET justificatifs.

Un depot externe est toujours un document libre, sans fiche, resultat de
controle ni metadonnees de rapport, y compris lors d'un appel direct au service.
Il ne modifie pas le statut ni la facturation. Le recontrole reste une action
distincte et un delegataire autorise ne peut y joindre aucun fichier.
Les categories et les trois audiences de confidentialite restent inchangees.

L'application ponctuelle des profils aux comptes existants doit sauvegarder
les anciens droits et ne modifier que users.portal_permissions. Elle ne doit
ni reactiver/restaurer des comptes, ni toucher aux mots de passe, aux categories,
aux affectations ou aux services. Ne plus rejouer l'ancien script d'ouverture
generale apres avoir applique ce profil.

### Retrait de rendez-vous et changement de technicien

Le retrait d'un RDV futur demande une confirmation et verifie la date de debut
sous verrou : un rendez-vous commence ou passe ne peut pas etre retire. Le
RDV est supprime logiquement, la prestation repasse en prise de RDV et les
lignes de lot non traitees sont liberees pour etre placees de nouveau. Les
preuves de controle, lots traites/archives et autres RDV futurs de la meme fiche
bloquent le retrait. Documents, facturation et historique sont conserves ;
aucun appel CRM ni envoi de message n'est declenche par ce retrait.

Le changement de technicien est accessible depuis la categorie RDV en attente
de visite et la fiche dossier. Les listes ne proposent que des techniciens
internes non supprimes. Les absences, chevauchements distants et habilitations
manquantes sont retournes sous forme de conflits, avec confirmation explicite
avant un deuxieme envoi force. Une adresse identique ou distante de moins de
1 km conserve l'exception de chevauchement deja definie.

Les controles bloquants (droits internes, version du dossier, date de
modification du RDV, compte desactive et controle engage) ne sont jamais
contournes. Un placement force est trace dans l'historique interne avec acteur,
technicien precedent, rendez-vous en chevauchement et absences constatees.
La liste des dossiers est rechargee en AJAX apres reaffectation, sans changer
ses filtres ou sa page de pagination. Aucun nouvel import ou migration requis.

### Reintroduction progressive : lot 1, interface uniquement

Apres le retour applicatif dd27c5ab, ce premier lot ne modifie que l'interface
de la liste des dossiers. Aucune requete serveur, regle de droits, migration,
dependance ou configuration de service n'est changee.

L'attribution du suivi planning met a jour la cellule et sa version a partir
de la reponse PATCH. Aucun GET de liste n'est ajoute dans le cas courant.
Un filtre ou tri dependant du responsable necessite encore une lecture AJAX,
mais sans squelette ni masquage du tableau ; focus et positions de defilement
sont conserves. Une lecture anterieure ne peut pas ecraser une attribution
confirmee plus recente. Un echec incertain ne rejoue jamais automatiquement
l'ecriture : une verification explicite est requise.

La carte d'adresse s'ouvre uniquement au clic ou a l'activation clavier du
bouton, jamais au simple survol ou focus. La vue initiale montre la France
metropolitaine et la Corse ; un site hors de cette emprise l'etend. Une seule
carte est reutilisee et les coordonnees deja chargees restent en cache local.

Les changements de calendrier, les commentaires dans tous les etats et les
filtres multi-societes du lot retire restent exclus de cette livraison.
Les tests de requetes et de confidentialite du serveur restent inchanges.
Le deploiement cible seulement la revision de retour dd27c5ab ; ne pas rejouer
les anciens paquets f55c17f5 ou leurs scripts de profils externes.

### Reintroduction progressive : lot 2, societes et navigation

Ce lot cible le lot 1 valide (410be80b) et conserve son attribution silencieuse
et sa carte au clic. Il ne modifie pas les requetes des calendriers, les droits,
les automatismes, les emails, les SMS, les index ou les services.

Le filtre societes est multiple et recherchable, avec union client/delegataire
puis intersection avec les autres filtres. Les liens historiques delegataire_id
restent acceptes. Categories, pagination, historique de navigation et export
conservent la selection. Les dossiers supprimes et les acces externes ne sont
pas elargis par ce filtre.

La validation d'existence se fait sur le tableau parent en une requete SQL,
pas une par identifiant. La forme liste, le maximum de 250, les entiers positifs,
les doublons et les identifiants inconnus restent controles. Des tests verifient
ce budget pour 1, 25 et 187 societes, et l'absence de requete supplementaire
lors de l'affichage des noms deja charges.

La colonne Societe et les exports distinguent le client du delegataire, avec
repli sur leurs coordonnees saisies manuellement. La prise de RDV affiche la
societe cliente en premier. Le beneficiaire n'est jamais pris pour l'organisation
cliente et aucune affectation n'est inferee depuis l'auteur ou l'email.

L'oeil de toutes les demandes natives ouvre directement le dossier dans l'onglet
courant, premier placement comme replacement, sans declencher le clic
de selection de la ligne. Le lien du recapitulatif garde aussi l'onglet courant.
Les demandes historiques sans dossier natif gardent
leur detail existant. Aucun import ni migration n'est requis.

Validation locale : 2051 tests PHP, 281 tests JavaScript et build de production.
Comparaison MySQL 8.0.46 sur donnees synthetiques (17624 dossiers, 19356 RDV,
196151 activites) : 144 mesures sequentielles, 96 requetes avec quatre processus
simultanes, aucune erreur. Les reponses JSON du calendrier restent identiques
et la selection de 187 societes utilise une seule requete de validation.
Ces mesures locales sous PHP CLI 8.5 ne garantissent pas les latences en
production sous PHP 8.4 ; aucune cause certaine de la saturation precedente
n'est deduite de ce test. Les changements de calendrier restent exclus.

### Reintroduction progressive : lot 3, commentaires et confirmations

Base serveur requise : lot 2 (698e0fe9). Les filtres et requetes de selection
des calendriers, les regles de disponibilite et les index restent inchanges.

Clients et delegataires peuvent commenter dans toutes leurs categories
accessibles, seulement si les droits de lecture ET d'ajout sont actifs.
Les affectations, comptes desactives, categories fermees et dossiers supprimes
restent controles. Aucun droit stocke n'est reecrit. Les notes internes restent
privees, le depot de documents reste reserve aux clients et un commentaire
simple ne change ni le statut ni le cycle de recontrole.

Les confirmations reprennent l'email valide actuel du dossier avant les
anciennes donnees du RDV. Les anciens formats gardent leur repli sur la premiere
adresse valide ; aucune adresse fictive n'est inventee. Le chargement groupe
des dossiers est deja assure par le serialiseur de documents du calendrier :
aucune requete par RDV n'est ajoutee. Un test verifie une seule lecture des
dossiers pour 1 et 30 RDV, sur les evenements et sur la recherche.

Les RDV places de Prendre un RDV et des RDV utilisent le meme tooltip :
technicien, fiche, adresse complete, beneficiaire, telephone et horaires.
Affichage sur survol ou focus clavier, fermeture sur Echap, defilement,
redimensionnement ou retrait de l'evenement. Le contenu est insere en texte,
sans HTML execute. Ce tooltip n'appelle aucun service de trajet ; les
propositions conservent leur apercu de trajets existant.

Aucun import, seeder, migration, changement de configuration mail/SMS,
activation de compte, remise a zero de droits ou reprise de job. Les tests
empechent les appels externes et simulent les envois ; aucun message reel
n'est expedie. Le filtrage des RDV annules/en probleme est reserve au lot 4.

Validation locale : 2059 tests PHP (limite CLI de 512 Mio pour les fixtures de
gros fichiers), 285 tests JavaScript, build isole sans .env et test navigateur.
Sur les memes volumes synthetiques que le lot 2 : 144 mesures sequentielles et
96 avec quatre processus simultanes, aucune erreur. Empreintes SQL et nombres
de requetes identiques sur les 24 scenarios compares. Le test navigateur
reutilise un seul tooltip sur 100 affichages, sans requete reseau ni execution
de HTML injecte. Ces mesures locales ne garantissent pas les delais production.

### Reintroduction progressive : lot 4, coherence du planning

Base serveur requise : lot 3 (524c8905). Les lectures operationnelles optent
dans un scope explicite, jamais un filtre global de modele : seuls les RDV
planifies et non supprimes, non lies a une prestation annulee/en probleme ou
a un dossier supprime, occupent le planning. Le controle est par prestation,
pas par dossier entier. Les RDV planifies sans dossier et les statuts historiques
non identifies restent visibles ; ils ne sont pas reclasses automatiquement.

Le meme filtre s'applique aux calendriers de placement/suivi, aux conflits de
creneaux, a l'agenda technicien web/mobile et aux prochains calculs de trajets.
L'historique du dossier et la recherche des anciens RDV restent disponibles.
Aucun RDV, liaison, document, commentaire ou statut stocke n'est supprime ou
reecrit par ce correctif. Le mode V1 garde ses requetes et comportements.

Un signalement de probleme retire immediatement le RDV du calendrier courant
et recharge sa fenetre une fois. Le filtre de calendrier "Problemes uniquement"
n'est plus propose en V2, puisqu'ils sont a traiter hors du planning actif.
Le detail historique reste consultable via la recherche.

La condition de rattachement utilise un EXISTS avec jointure sur les cles
primaires, plutot que deux sous-requetes de relations imbriquees. La migration
2026_10_28_140000_add_appointment_planning_window_index ajoute uniquement
l'index appointments_planning_window_index (ends_at, starts_at, technician_id).
Les mesures sans cet index retrouvent le mauvais choix de l'index de statut
sur certaines fenetres ; l'index temporel rend la selection de periode selective.
Creation, suppression et recreation de l'index sont testees sur MySQL 8.0.46.

Le lanceur de mise a jour autorise cette seule migration supplementaire et
l'execute apres sauvegarde, pendant la maintenance V2, avant la reouverture.
Ne pas executer git pull ou des migrations manuelles avant le paquet scelle.
Aucune modification de service partage, de configuration, de droit externe,
de mot de passe ou de mode mail/SMS ; aucun message ni job n'est rejoue.

Validation : 2070 tests PHP, 287 tests JavaScript, 240 mesures de parcours
sequentiels/concurrents et 324 comparaisons ciblees de requetes sur MySQL 8.0.46.
Les listes retenues par MySQL sont comparees a un filtrage PHP independant ;
les plans testes utilisent l'index temporel puis les cles primaires de liaison.
Les 9 fenetres techniciens/periode sont conformes, aucune erreur de parcours.
Le test Docker complet passe : import synthetique, runtime dedie, TLS, queue,
Reverb, sauvegarde/migrations, echec simule et reprise, politiques mail et
deux domaines avec retour arriere. Aucun reseau externe ni identifiant reel.
PHP local de test : 8.5 (limite CLI 512 Mio pour les gros fichiers de test) ;
production 8.4 inchangee. Ces essais ne garantissent pas les latences serveur.

### Nom Cofrac et sélection des prestations

Le formulaire partagé de création (équipe et portail client) utilise une sélection
multiple compacte, recherchable, avec une validation sur le bouton visible. Aucun
chargement distant ni changement du contrat `service_ids[]` ou des autorisations.

`cofrac:correct-labels` audite uniquement les champs de texte métier autorisés :
prestations, noms affichés, modèles mail, documents, commentaires et historique
natifs, y compris les lignes supprimées logiquement. Les archives brutes restent
intactes : leur texte est normalisé à l'affichage. Les types et identifiants
techniques historiques, clés de liaison, URLs, emails, chemins et fichiers ne
sont pas renommés. Ne pas faire de remplacement global dans un dump SQL.

Depuis `/var/www/cofrac2`, avec l'identité runtime et un environnement propre :

```bash
sudo -u cofrac2-app env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin \
  HOME=/var/lib/cofrac2-app php8.4 artisan cofrac:correct-labels --confirm-production
sudo -u cofrac2-app env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin \
  HOME=/var/lib/cofrac2-app php8.4 artisan cofrac:correct-labels --apply --confirm-production
```

L'application affiche l'identifiant de sauvegarde, pas son contenu personnel.
Préimages privées en `storage/app/private/cofrac-label-corrections/<uuid>.jsonl`
(mode 0600, répertoire 0700), synchronisées avant chaque transaction de 250
lignes au maximum. Pas de mise à jour d'`updated_at`, de statut, de droits, de
mot de passe, d'événement Eloquent ou d'envoi. Une seconde exécution est sans
effet. Retour arrière des seules valeurs non modifiées depuis :

```bash
sudo -u cofrac2-app env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin \
  HOME=/var/lib/cofrac2-app php8.4 artisan cofrac:correct-labels \
  --restore=IDENTIFIANT_UUID_AFFICHE --confirm-production
```

Un conflit de restauration est signalé et n'écrase jamais une modification
ultérieure. Le lanceur du paquet rouvre les deux domaines avant cette correction
ponctuelle ; son éventuel échec ne remet pas le site en maintenance.

### Une fiche par création et résultat des emails

La création interne et client exige exactement une fiche technique, y compris
pour un appel direct à `DossierRegistry`. Le champ reste recherchable et utilise
`service_ids[]` avec un seul élément pour préserver le contrat existant. Aucun
dossier ni rattachement historique n'est modifié ; le filtre des dossiers reste
multisélection.

Chaque NOUVEL email rédigé depuis la fiche dossier est rattaché à une activité
interne privée. La confirmation indique l'enregistrement de la demande, pas la
réception. Le suivi distingue attente, traitement, acceptation par le serveur,
refus, blocage et résultat non confirmé. Les anciens jobs et activités non
instrumentés restent « résultat non disponible » ; ils ne sont pas rejoués.
Les corps de mail restent internes et ne sont jamais renvoyés par l'API de suivi.

Le mailable utilise le transport global existant et les hooks natifs du worker.
Les demandes suivies ont une tentative et un délai de 90 secondes : ni un job
rejoué ni un timeout ambigu ne doivent émettre un doublon. Un mail accepté n'est
jamais rétrogradé en échec par un callback tardif. Sans confirmation SMTP, le
résultat reste indéterminé et un renvoi requiert une vérification humaine.
Les autres mails et la réinitialisation des mots de passe gardent leur politique.

Suivi : une requête indexée par dossier, 10 résultats, projection des seules clés
JSON nécessaires. Actualisation toutes les 8 secondes uniquement tant qu'un
mail est en attente et que la section/page est visible, maximum 60 vérifications.
Un bouton permet une vérification supplémentaire sans renvoyer d'email. Pas de
rechargement de page ni de squelette. Pas de nouvelle migration, de changement
de droits ou de mode SMTP/SMS, ni d'envoi réel pendant les tests.

Le prochain lanceur vérifie le périmètre à l'aide du futur updater épinglé et de
son mode `--check-scope` AVANT la maintenance. Le même garde-fou est réutilisé
pendant l'application. Les tests refusent explicitement une configuration SQL
ou un seeder non autorisé avant toute modification du serveur.

### Lot independant : confirmations mail, navigation et signalements

Les nouvelles confirmations du planning et du detail RDV ont un suivi persistant
propre, y compris sans dossier lie : demande enregistree, attente, en cours,
accepte par SMTP, echec, bloque ou resultat non confirme. Aucun ancien job n'est
rejoue. Le bouton ne pretend plus que le mail est deja envoye lors de sa mise en
file. Le resultat est consulte par GET, sans corps de mail ni exception brute,
uniquement par les gerants/plannings/admins. Le suivi est borne a 10 demandes et
60 actualisations, uniquement quand le panneau est visible. Changer de RDV ou
fermer le detail annule le suivi precedent. Une tentative maximum evite les
renvois automatiques ambigus ; la reception finale ne peut pas etre garantie.

La migration additive 2026_10_28_200000_create_appointment_mail_deliveries_table
cree uniquement le suivi des nouveaux emails. Aucun compte, droit, mot de passe,
ancien email ou statut de dossier n'est modifie. SMTP reel et SMS simules restent
configures comme avant. Les tests utilisent uniquement des transports en memoire.

L'oeil et le lien de recapitulatif gardent l'onglet courant. Les commentaires
s'affichent au survol/focus du nom uniquement, jamais du telephone ou de la ligne.
Le lot conserve strictement FullCalendar et les endpoints/periodes de chargement
existants. Les autres corrections locales (403 login et identite des signalements)
font partie de ce premier lot, pas du remplacement du calendrier.

### Lot independant : calendrier sur mesure et retour arriere

Le second commit change seulement le moteur des blocs de calendrier Prendre un
RDV et Les RDV. L'aside, le header, les formulaires, cartes Mapbox, endpoints,
fenetres de chargement et validations de placement restent ceux de l'application.
Les cartes affichent beneficiaire, fiche, code postal/ville et technicien, avec
les tooltips existants. Les fenetres sont centrees et defilables sur petit ecran.
Le mode semaine groupe par heure ; les cartes s'adaptent au texte, les heures
affichees et non leur hauteur representent la duree. Aucun glisser-deposer ajoute.

La configuration `COFRAC_CALENDAR_ENGINE` vaut `fullcalendar` par defaut. Le lot 1
conserve strictement le moteur existant. Apres le deploiement du lot 2 seulement :

```bash
sudo bash /var/www/cofrac2/tools/deploy/set-production-calendar.sh native
```

Pour revenir immediatement a l'ancien calendrier, en conservant TOUS les autres
correctifs et TOUS les nouveaux RDV, sans rollback de code ou de base :

```bash
sudo bash /var/www/cofrac2/tools/deploy/set-production-calendar.sh fullcalendar
```

Le script sauvegarde la configuration privee et son marqueur, modifie uniquement
la cle calendrier, recompile le cache et recharge gracieusement le seul PHP V2.
Il conserve les autres valeurs .env octet pour octet, compare les reglages avant/
apres, met a jour l'empreinte runtime et restaure la configuration precedente si
le controle echoue. Aucun email/SMS de test, worker rejoue ou Apache/MySQL partage
modifie. Actualiser les onglets deja ouverts pour charger le moteur choisi.
La demonstration `/local/calendar` et ses donnees fictives restent fermees en
production ; le parametre public `?calendar=native` ne change pas la configuration.

Les propositions automatiques de RDV sont generees du lundi au vendredi uniquement,
a l'analyse initiale comme lors d'un changement de periode. Le samedi reste
affiche pour les RDV deja places et les placements manuels ; aucun RDV existant
n'est supprime ou deplace par cette regle. Aucune migration ou configuration requise.

### Retours planning du 29 octobre 2026

- Suggestions conservees, mais compactes et neutres : icone, mention Suggestion,
  horaire et technicien. Aucun beneficiaire, adresse ou fiche copie sur ces cases.
  Selection et infobulles trajets restent disponibles ; les vrais RDV gardent
  leurs informations. Le badge fiche des demandes a placer passe sur plusieurs
  lignes si necessaire au lieu de devenir `C...`.
- Les heures de saisie sont des heures Europe/Paris. Les ISO avec offset ou UTC
  sont convertis avant stockage dans les colonnes DATETIME historiques locales.
  L'offset saisonnier est explicite dans les retours JSON. Les heures inexistantes
  au passage a l'heure d'ete sont refusees. Aucune reecriture des anciens RDV : un
  ancien decalage doit etre verifie et corrige explicitement, jamais devine.
- Pour un dossier selectionne a placer/replacer, un point historique non valide
  n'est plus une preuve de bonne localisation. Le geocodage controle le type
  adresse, la pertinence, le code postal et la ville fournis ; les points de ville
  ou de code postal seuls ne servent plus a proposer un technicien ou un trajet.
  Le controle est limite au dossier choisi, avec le cache court existant, sans
  geocoder toute la liste ni reecrire les archives. Une adresse non localisee
  reste dans les demandes, mais demande correction avant analyse. Les corrections
  d'adresse deja validees sur le dossier sont prioritaires.
- Les trois techniciens qualifies les plus proches sont inclus en plus des
  techniciens couvrant le secteur. Comptes externes, inactifs et points GPS invalides
  sont exclus. Les distances de secours sont indiquees a vol d'oiseau, avec duree
  estimee, pas comme un itineraire routier Mapbox.
- Un bouton de blocage ouvre une saisie de date et de periode (journee, matin avant
  12 h, apres-midi a partir de 12 h), avec plusieurs techniciens actifs. Le lot est
  atomique, limite a 200 techniciens, verrouille comme le placement de RDV, et refuse
  les conflits absence/RDV sans ecraser d'evenement. Aucun mail n'est envoye.
- Le bouton Supprimer reste a droite des dossiers ; l'oeil reste a gauche.
  La categorie Probleme RDV permet annulation/suppression de la selection de la
  page (100 dossiers maximum), avec confirmation, protection de version et audit.
  La suppression groupee refuse les dossiers contenant aussi d'autres etats actifs
  ou finalises. L'annulation ne touche que les prestations en probleme RDV.
  Suppression reversible, documents, RDV historiques et facturation conserves.
  Aucun nettoyage automatique des anciens dossiers et aucune execution en production
  lors du deploiement. Aucune migration de schema sur ce lot.

L'integration des RDV MAR apres travaux est volontairement en attente de la
documentation API. Ils ne sont pas encore inclus dans les disponibilites ; ne pas
presenter le planning comme exhaustif tant que cette connexion n'est pas validee.
Les tests ne font aucun appel API ni envoi reel.

Contrat utilise pour distinguer adresse, ville, pertinence et contexte postal :
[documentation officielle Mapbox Geocoding](https://docs.mapbox.com/api/search/geocoding-v5/).

### Profil et notifications des comptes externes

Le menu du compte propose Mon profil au-dessus de Deconnexion, pour les clients
et delegataires comme pour l'equipe interne. La page affiche les informations du
compte, son organisation et permet de modifier prenom, nom et telephone. L'email
de connexion, les droits et l'organisation ne sont pas modifiables en libre-service.
Le mot de passe se change avec verification du mot de passe actuel, confirmation,
rotation du remember_token et suppression des autres sessions SQL enregistrees.
Le parcours obligatoire de premiere connexion reste distinct et ne peut pas etre
contourne par les formulaires du profil. La page est privee et non mise en cache.

Le fonctionnement historique a ete verifie dans la copie locale du code Cofrac :
ConfigController::configPartenairePost, config/list-partenair.blade.php et
DossierController::statusChanged/addComment. L'ancien choix des statuts et des
commentaires est repris dans une preference par compte, et non dans une liste
d'identifiants modifiant chaque statut global. Une option de nouveau document
partage est egalement disponible. Aucun changement de droits de consultation.

Migration requise : 2026_10_29_150000_add_portal_notification_preferences_to_users.php.
La nouvelle colonne JSON users.portal_notification_preferences est nullable.
Tous les comptes restent sans notification automatique tant que leur titulaire
n'a pas enregistre et active ses preferences. Aucun backfill des abonnements,
rejeu d'historique, seed ou envoi pendant cette migration ou l'enregistrement.
Les comptes internes conservent leurs preferences technicien existantes ; les
nouveaux reglages de notification sont reserves aux comptes externes actifs.

Le profil accepte de 1 a 10 emails destinataires (un par ligne, virgules et
points-virgules egalement acceptes), distincts de l'email de connexion. Les adresses
sont validees, normalisees et dedoublonnees. Les anciens abonnements sans liste
explicite continuent d'utiliser l'email du compte ; une liste vide ou invalide
ne declenche aucun envoi. Aucun abonnement n'est active automatiquement.
Les destinataires sont stockes dans le JSON existant : aucune migration
supplementaire. Enregistrer les preferences n'envoie ni test ni historique.

Evenements : changement vers un statut choisi parmi les categories accessibles,
nouveau commentaire partage et nouveau document natif partage. Les observateurs
couvrent les ecritures Eloquent natives, y compris les automatismes de workflow ;
les imports/archives via query builder ne rejouent pas les notifications. Une
extension de partage notifie seulement la nouvelle audience. Les ajouts de
l'utilisateur lui-meme et les actions privees ne le notifient pas.

L'envoi utilise SendPortalNotification et le worker habituel apres le commit
de la transaction externe. Un job et un email separes par adresse evitent
d'exposer les destinataires et permettent des reprises independantes. Le job
ne transporte que des identifiants, le type d'evenement et l'empreinte SHA-256
de l'adresse, sans email ni contenu metier. Un destinataire retire avant le
traitement est ignore ; une adresse ajoutee ensuite ne recoit pas les anciens
evenements. Les jobs deja en attente avant cette evolution gardent uniquement
l'email du compte s'il figure encore parmi les destinataires autorises.
Avant l'envoi, relire les preferences, les droits, l'affectation,
la categorie et la visibilite ; ignorer un evenement supprime ou devenu interdit.
Les emails sont en francais, sans texte de commentaire ni piece jointe, avec un
lien authentifie vers le dossier. La configuration mail globale et ses verrous
de livraison/simulation restent prioritaires. Aucun canal SMS ou push ajoute.
Appliquer la migration et renouveler le worker avec le deploiement normal ; ne
pas utiliser queue:retry all pour activer cette fonctionnalite.

### Dates de RDV dans la liste des dossiers externes

Les clients et delegataires voient la date et la plage horaire directement dans
Mes dossiers : colonne Date RDV sur ordinateur, sous le beneficiaire sur mobile.
Le prochain RDV courant est prioritaire, sinon le dernier RDV enregistre ; une
ancienne visite importee et archivee est explicitement indiquee Date historique.
Les creneaux annules, en probleme, supprimes hors archive historique et les
prestations revenues en prise de RDV ne sont pas presentes comme confirmes.
Les dates/heures restent celles de Paris, sans conversion implicite des anciens
DATETIME. Une seule requete groupee charge au maximum un RDV par dossier de la
page courante ; aucun chargement de tous les RDV ni requete par ligne. Les droits
d'affectation et de categories restent inchanges. Aucune migration pour cet affichage.

### Heure du calendrier et adresse non trouvee

Le calendrier natif utilise Europe/Paris pour ses jours, heures, clics, plages,
cartes et changements de mois, independamment du fuseau du navigateur. La saisie
10:40 reste 10:40 en hiver et en ete, y compris avec un navigateur UTC. Aucune
modification de l'horloge systeme, de MySQL ou des anciens RDV en base.

Les formulaires de dossier internes et clients proposent la recherche Mapbox,
avec temporisation et annulation des anciennes recherches. Adresse non trouvee
affiche code postal et ville. Le texte de l'adresse initiale est conserve et
une recherche serveur explicite valide la commune / zone postale. Le modal de
correction accepte aussi code postal + ville et propose des communes. Les
coordonnees du navigateur ne sont jamais acceptees comme preuve de localisation.

La precision city est conservee dans inspection_geocode (JSON existant), et dans
les nouveaux RDV correspondants. Le planning indique une position approximative
et des trajets estimes. Deux centres de commune identiques ne permettent pas
l'exception de chevauchement pour des adresses a moins d'un kilometre ; il reste
possible de forcer explicitement le placement avec l'audit existant. Une commune
non reconnue, une incoherence postale ou une panne Mapbox laisse le formulaire
intact avec un message, sans position devinee. Aucun service de geocodage ne peut
garantir 100 % de resultats. Aucun geocodage global de l'historique.

Aucune nouvelle migration, aucun seeder, import, envoi ou changement mail/SMS.
Contrat des types place/locality/postcode :
[documentation Mapbox](https://docs.mapbox.com/api/search/geocoding-v5/).

### Agenda et listes externes : dates et references de lot

- L'action « Bloquer une demi-journee » est disponible dans la barre du calendrier,
  y compris agrandi, sur la prise de RDV et les RDV. Elle reutilise le modal et
  les controles d'autorisation/conflit existants, avec la date Paris affichee et
  les techniciens coches preselectionnes. Le choix journee/matin/apres-midi reste
  modifiable ; aucun RDV n'est deplace ou supprime pour creer une absence.
- La colonne Date RDV reste presente dans toutes les categories des listes internes
  et externes. Cote portail, un seul RDV est charge par dossier et par page : RDV
  actif prioritaire, puis ancien creneau si aucun actif n'existe. Les dates annulees,
  a replanifier ou historiques sont identifiees comme telles, jamais confirmees.
  Les categories et affectations autorisees restent obligatoires.
- Le numero de lot reprend le libelle importe/saisi, sinon le lot effectivement
  rattache a un RDV du dossier. Le meme calcul sert aux listes, fiches et exports.
  Un filtre textuel dedie existe en interne et cote portail, avec recherche
  litterale des caracteres `%` et `_`, pagination et perimetre d'acces conserves.
- Le formulaire interne propose « Numero de lot (facultatif) » pour saisir/corriger
  la reference affichee. Il ne cree pas de lot et ne change aucun rattachement ou
  droit d'acces ; vider ce champ reutilise le lot deja lie. Aucune reference n'est
  inventee ni aucun rapprochement historique effectue automatiquement.
- Aucune nouvelle migration, import, seeder ou activation d'envoi n'est necessaire.
  Les reglages de notifications et les modes mail/SMS sont conserves.

### Correction de la recherche de communes (29 octobre 2026)

Le filtre Mapbox `types=postcode` ne permettait pas de distinguer les communes
partageant un meme code postal. La suggestion pouvait donc designer Saint-Clar
au lieu de Bives, ou Saint-Trivier-de-Courtes au lieu de Lescheroux. Les libelles
Mapbox complets avec departement/pays pouvaient ensuite echouer a la validation.

- Les recherches explicites par code postal/commune utilisent desormais l'API
  publique `https://geo.api.gouv.fr/communes`, sans compte ni nouvelle cle.
  Les rues et adresses precises restent recherchees avec Mapbox.
- Le nom saisi filtre la liste officielle des communes du code postal (accents,
  casse et ponctuation normalises), jamais la seule zone postale representative.
- Le choix est identifie par `commune.CODE_INSEE_CODE_POSTAL`. Il est confirme
  cote serveur avant l'enregistrement, contre le nom et les codes postaux officiels.
  L'identifiant reste dans le champ historique `mapbox_id` pour compatibilite ;
  les nouvelles metadonnees precisent `provider=geo_api_gouv_fr` et `precision=city`.
- Le point utilise est le centre de la commune, explicitement approximatif. Il ne
  prouve jamais que deux RDV sont a moins de 1 km. Aucune adresse exacte n'est inventee.
- Les listes publiques par code postal sont mises en cache 24 h ; pas d'appel
  externe par ligne de planning ni geocodage en masse des anciens dossiers.
  Les pannes HTTP ne sont pas mises en cache et ne changent aucune adresse sauvegardee.
- Le serveur doit pouvoir joindre `geo.api.gouv.fr` en HTTPS. Le lanceur du paquet
  verifie cet acces sur les deux exemples publics AVANT toute maintenance.
- Aucun import, seeder, nouvelle migration, envoi de mail/SMS ou reinitialisation.
  Les dossiers existants ne changent qu'apres validation explicite de leur adresse.

Reference : [documentation officielle des communes](https://geo.api.gouv.fr/decoupage-administratif/communes).

### Selection d'une commune pre-remplie et erreurs du planning (2 novembre 2026)

- Un ancien nom tronque tel que `44310 SAINT-PHILBERT-DE-GRAND-LI` est bien
  retrouvable dans le referentiel public. Il ne constitue pas une selection
  canonique : la validation serveur ne doit jamais choisir arbitrairement une
  autre commune partageant le code postal.
- Le formulaire relance maintenant la recherche au focus d'une valeur deja
  remplie, y compris apres sa reouverture sur erreur. Valider sans suggestion
  selectionnee ouvre la recherche au lieu de soumettre une valeur non confirmee.
  Un raccourci permet de chercher uniquement code postal + commune du dossier ;
  le lieu-dit reste dans son champ distinct et n'est pas ecrase.
- L'analyse et le rechargement du calendrier utilisent des URL relatives au
  domaine courant. Une reponse HTML, une session expiree ou une erreur de proxy
  ne sont plus affichees comme une erreur brute de decodage JSON. Le code HTTP
  reste visible ; aucune requete de placement n'est rejouee automatiquement.
- Les erreurs 5xx Laravel de ces deux routes ajoutent une reference UUID dans
  `X-Error-Reference`. La ligne privee `Planning API request failed.` conserve
  reference, route, statut, identifiant de compte deja en memoire, identifiant
  d'operation natif valide et emplacements techniques. Aucun corps de requete,
  adresse, email, jeton ou message brut d'exception n'est ajoute a ce diagnostic.
  Aucun mail n'est envoye automatiquement. Une erreur generee en amont de
  Laravel peut rester sans reference et necessite alors les journaux Apache/PHP.
- Le cas signale avait deja ete place lors de la verification en lecture seule :
  la cause de sa precedente reponse HTML n'a pas ete reproduite. Le diagnostic
  ne constitue donc pas une preuve de correction de cette cause sous-jacente.
- Aucun import, migration, seeder, envoi ou changement de configuration requis.
  L'integration MYMAR et les rendez-vous existants restent inchanges.

### Communes abregees et reprise automatique du planning (2 novembre 2026)

- Le dossier signale avec `33820 BRAUD ET ST LOUIS` etait rejete car le nom
  officiel est `Braud-et-Saint-Louis`. La normalisation commune aux recherches
  publiques et a la validation des resultats Mapbox developpe uniquement les
  mots entiers `St` et `Ste` en `Saint` et `Sainte`, apres nettoyage des accents,
  tirets et ponctuations. Les autres morceaux de noms restent inchanges.
- Le repli automatique du planning utilise cette meme correspondance pour le
  dossier selectionne uniquement. Il conserve les controles de code postal et
  d'unicite : ni un nom partiel ni un code postal partage ne suffisent pour
  choisir une commune arbitrairement. Deux communes devenues equivalentes
  apres normalisation restent ambigues et ne sont pas resolues automatiquement.
- Une localisation sur la commune reste approximative et ne prouve pas que
  deux adresses sont distantes de moins de 1 km. La voie / le lieu-dit d'origine
  reste affiche ; l'analyse ne reecrit aucun dossier ou rendez-vous.
- Le cache cible du planning passe en `planning-location-v4` pour ne pas reutiliser
  les anciens echecs pendant cinq minutes. Aucun vidage global du cache, reprise
  en masse, migration, envoi ou changement de configuration MYMAR n'est requis.

### Adresse affichee et periode des RDV (30 octobre 2026)

- Selectionner une commune dans la correction d'adresse conserve desormais la
  voie / le lieu-dit du dossier. Un champ distinct permet de completer cette voie
  pour l'affichage ; elle n'est pas envoyee au geocodeur en mode commune.
  Le point approximatif reste le centre officiel de la commune selectionnee.
- Pour les anciennes corrections ayant remplace la voie par le nom de commune,
  le formulaire peut pre-remplir l'ancienne voie depuis une chaine d'audit prouvee
  (25 corrections maximum). Cette proposition ne modifie pas la base sur lecture :
  l'operateur doit verifier le champ puis Valider. Aucune restauration en masse.
- Une adresse precise selectionnee reste resolue et verifiee cote serveur ;
  le champ de voie affichee ne peut pas remplacer le resultat precis de Mapbox.
- Le filtre de periode concerne uniquement la date du rendez-vous. L'ancien
  choix creation/RDV est retire. Les anciens parametres `date_field` sont ignores,
  y compris dans les compteurs, les reponses AJAX et les exports. La colonne de
  creation du dossier reste disponible, mais ne pilote plus la recherche par date.
- Aucun import, seeder, nouvelle migration, envoi ou changement de configuration.
  Les RDV existants, reglages SMTP et modes SMS sont conserves.

### Validation des adresses a la creation et reprise GPS (30 octobre 2026)

- Les formulaires internes et clients exigent une adresse d'intervention.
  En mode precis, une suggestion Mapbox doit etre selectionnee. Le navigateur
  invalide la selection apres modification ; le serveur confirme aussi son
  identifiant et ses coordonnees avant toute creation, sans faire confiance
  aux coordonnees transmises par le navigateur.
- Le mode "Adresse non trouvee" conserve la voie libre et exige le code postal
  a 5 chiffres et la ville. Une selection de suggestion n'est pas obligatoire
  dans ce mode, mais l'association commune/code postal doit etre confirmee
  par le referentiel officiel avant enregistrement. La voie est conservee.
- A la selection d'un dossier sans GPS fiable pour le planning, on tente
  l'adresse precise puis la commune. Les champs code postal/ville du dossier
  sont prioritaires ; sinon le dernier code postal isole de 5 chiffres et
  la ville qui le suit sont extraits de l'adresse complete.
- Un code postal sans nom n'est utilise que s'il correspond a une commune
  unique. Un nom incoherent, plusieurs communes ou un service indisponible
  restent un echec explicite : aucun premier resultat choisi au hasard.
- La reprise est limitee au dossier selectionne et mise en cache 5 minutes,
  sans mise a jour silencieuse du dossier ni traitement du backlog. La position
  approximative reste signalee et ne permet jamais l'exception de chevauchement
  pour des RDV supposes a moins de 1 km. Le departement retrouve est utilise
  dans l'analyse des techniciens, sans reecrire l'adresse conservee.
- Aucun import, migration, seeder, modification MYMAR ou changement des envois.

### Recherche par beneficiaire dans les portails (30 octobre 2026)

- Le portail client/delegataire recherche aussi le libelle de beneficiaire
  importe (`legacy_label`), utilise dans la liste quand les champs natifs sont vides.
- La recherche commune sait rapprocher un prenom et un nom stockes separement,
  dans les ordres prenom/nom et nom/prenom. Les espaces multiples ou inseparables
  et les retours a la ligne d'un texte colle ne bloquent plus cette recherche.
- Les caracteres SQL `%`, `_` et `!` restent litteraux. Les criteres sont lies
  a la requete SQL ; aucun filtrage PHP de la seule page de pagination.
- Les affectations, suppressions et categories autorisees restent appliquees
  avant la recherche et les compteurs. Aucun acces supplementaire, import,
  changement de donnees ou nouvelle migration.

### Livraison groupee : adresses, recherche et commentaires

- Le lot inclut la validation d'adresse a la creation interne/externe, le mode
  voie libre + commune/code postal verifies, la reprise GPS ponctuelle et la
  recherche par nom de beneficiaire importe ou nom/prenom separes.
- Les commentaires utilisent une barre compacte de mise en forme, chargee a la
  demande. Le contenu est nettoye cote navigateur et serveur ; les tooltips et
  variables textuelles des mails restent sans balises. Droits/portees inchanges.
  Voir `docs/commentaires-riches.md` pour la liste blanche et l'avis de securite
  Quill dont les formats concernes ne sont pas inclus dans le build.
- Le deploiement accepte les changements `package.json`/lock uniquement avec
  les assets Vite scelles prepares depuis la revision Git. Aucun `npm install`,
  `npm ci` ou Composer sur le serveur. Les dependances PHP restent interdites.
- `prepare-correctifs-delivery.php` produit un paquet prive depuis un export
  Git, sans .env local ni VITE_* herites, pour des revisions de depart explicites.
  Le lanceur verifie les fichiers, le perimetre du futur updater, PHP/DOM,
  l'absence de migration en attente et les deux domaines AVANT maintenance.
- La mise a jour sauvegarde la seule base V2, prepare les caches/assets puis
  rouvre les deux domaines. Aucun seeder, import, traitement global des adresses,
  modification des comptes/droits ou changement des reglages mail/SMS.
- MYMAR est ensuite copie en preparation privee DESACTIVEE dans
  `/var/lib/cofrac2-production/mymar-gateway-prepared/REVISION`. Aucun secret,
  compte SQL, service ou vhost n'est cree, et aucune source MYMAR n'est lue.
  Ce depot de code n'est pas encore une passerelle active et ne change aucun
  planning. L'installation du service et le rapprochement des techniciens
  restent des etapes distinctes avant la synchronisation.
- En cas d'echec, aucune restauration SQL automatique et aucun marqueur force.
  Une reouverture de secours n'est tentee que si code et preparation runtime
  correspondent, et passe tous les controles runtime habituels.

Validation du lot : 2663 tests PHP (20316 assertions), 390 tests JavaScript,
et repetition Docker complete avec MySQL 8.0.46, Apache/TLS, PHP-FPM, worker,
Reverb, double domaine, echec intermediaire et reprise. La preparation MYMAR
est aussi verifiee dans un contexte Linux/root jetable, sans SQL ni reseau.
La fixture runtime execute ensuite le lanceur epingle lui-meme : remote Git
local, faux referentiel HTTPS local, refus d'un paquet altere AVANT maintenance,
mise a jour reelle et preparation MYMAR privee sans changement des comptes.

### Plusieurs super-admins en exploitation

L'unicite du super-admin concernait l'import initial, pas l'exploitation apres
attribution volontaire de droits dans la gestion des comptes. Le controle de
deploiement exige maintenant au moins un super-admin interne actif (profil
interne 0/1/2, sans organisation externe), et accepte plusieurs comptes de ce type.
Un admin actif avec un profil externe, inconnu ou une organisation rattachee
reste refuse. Les comptes supprimes logiquement ne comptent pas comme actifs.

Le rapport indique `active_super_admins`, `disabled_super_admins` et la politique
`at_least_one_active_internal`. `single_super_admin` reste disponible mais vaut
false avec deux comptes actifs : il ne constitue plus un echec de controle.
L'import conserve son controle initial strict d'un unique super-admin seede.
Aucun compte, role, mot de passe ou droit n'est reecrit pour passer ces controles.

La repetition de deploiement conserve deux super-admins et leurs hashes, et
verifie aussi les refus avec zero admin actif, un admin externe et un admin
rattache a une organisation. Les controles fichier/stdin donnent le meme resultat.

### Placement MAR et noms des PDF (2 novembre 2026)

- Le choix manuel de duree avant l'analyse MAR est retire. La seule prestation
  MAR active "Visite apres travaux" fournit sa duree et ses habilitations.
  Les techniciens doivent etre actifs, habilites et faire partie des
  correspondances pilotes deja approuvees. Ces correspondances ne sont pas elargies.
- La prestation de production reglee a 50 minutes peut etre alignee a 60 minutes
  dans Cofrac uniquement avec `php artisan mymar:align-service-duration --apply`.
  Sans `--apply`, la commande est un controle sans modification. Elle ne modifie
  que cette duree de 50 a 60 ; une duree deja compatible reste inchangee.
  Un catalogue absent/ambigu ou une autre duree incompatible est refuse.
- Cette reservation d'une heure respecte les heures entieres du contrat MYMAR
  existant sans changer son code, schema, configuration ni passerelles. La duree
  et l'habilitation sont revalidees avant un nouveau placement. Aucun ajout
  d'ecriture de commentaires vers MYMAR n'est inclus dans ce lot.
- Les PDF telecharges depuis un dossier (natifs, archives et documents de lot)
  comportent le beneficiaire dans leur nom : nom/prenom ou raison sociale.
  Le libelle et la reference du rapport sont conserves, sans doubler un nom
  deja present. Seul le nom de reponse HTTP change : aucun fichier stocke
  n'est renomme et les autorisations restent inchangees.
- Deployer le paquet applicatif scelle puis executer l'alignement explicite
  avec le compte runtime `cofrac2-app`. Aucun seeder, import, migration nouvelle,
  placement de test, mail ou SMS de test n'est necessaire.

### Beneficiaire et adresse sur les rendez-vous MAR

- Les cartes MAR des plannings et de la prise de RDV affichent le beneficiaire,
  l'adresse (voie, code postal, ville), le type de visite, les horaires et le
  technicien. L'adresse complete reste disponible au survol et au clic.
- Ces libelles sont recuperes par un GET prive en lecture seule sur le lecteur
  existant (port 19847, `/v1/calendar-labels`). La passerelle des occupations et
  son contrat minimal restent inchanges. Aucun code, schema, compte ou reglage
  de l'application MYMAR n'est modifie ; aucun droit SQL supplementaire requis.
- Un appel borne par synchronisation alimente un cache de cinq minutes. Les
  pages ne font aucun appel MYMAR ni requete par rendez-vous. Les libelles sont
  relies uniquement si les identifiants RDV, dossier et technicien correspondent
  au cache d'occupations valide. Aucun email, telephone, document ou coordonnee
  GPS n'est ajoute a ce flux d'affichage.
- Un lecteur ancien, un refus HTTP ou des libelles invalides/perimes ne masquent
  jamais les occupations et ne modifient pas les controles de disponibilite.
  L'interface indique alors que le beneficiaire ou l'adresse est indisponible.
- Le deploiement applicatif seul ne suffit pas : le code du lecteur prive deja
  installe doit egalement etre mis a jour par une operation dediee et controlee,
  puis la synchronisation habituelle doit rafraichir le cache. Ne pas relancer
  l'installateur initial sur une passerelle existante.
- `prepare-mymar-reader-code-update.php` construit ce second paquet depuis la
  revision commitee. Son lanceur exige cette revision deja deployee et verifie
  les fichiers contre le checkout Cofrac avant toute interruption du lecteur.
  Seul le couple Apache/FPM prive 19847 est arrete quelques instants. Aucun
  compte SQL, droit, secret, liaison ou fichier MYMAR n'est modifie. Les appels
  de controle sont uniquement des GET ; un echec restaure le code precedent.

### Replacement rapide d'un rendez-vous natif

- Les details du dossier, ses prestations et le suivi planning ouvrent un petit
  formulaire cible : date, heure de Paris, duree et technicien. Un rendez-vous
  actif est deplace sans supprimer son historique, ses documents ou commentaires.
- En cas de conflit natif, les raisons sont affichees et un second accord
  explicite permet le placement force. Les controles MAR indisponibles ou un
  placement MAR en cours ne peuvent jamais etre contournes par cette option.
- Si le precedent rendez-vous a deja ete retire du planning, un nouveau est
  cree ; l'ancien n'est pas restaure. Les prestations engagees dans un controle
  restent protegees. Version, affectation et disponibilites sont revalidees sous
  verrou avant ecriture. Aucun traitement global ni envoi de test requis.

### Raccordement global des techniciens MYMAR

- `php tools/deploy/prepare-mymar-roster-activation.php` exporte le paquet depuis
  HEAD commite. Lancer son `apply-roster.sh` sur le Mac : aucun deploiement du
  site, maintenance ou redemarrage. Les contrats runtime doivent correspondre
  au code deja deploye ; aucun `git pull` n'est execute par ce paquet.
- Une lecture SQL bornee READ ONLY des comptes actuels conserve les liens
  existants et ajoute les identites confirmees, emails uniques ou noms complets
  uniques sans contradiction. Les cas ambigus et comptes sans homologue restent
  dans le rapport. Aucun compte, mot de passe, secteur ou habilitation modifie.
- Les cinq scopes prives sont elargis par ajouts seulement : occupations,
  lecteur, actions, cache/affichage et client de placement. Le cache complet et
  les identites sont verifies avant publication atomique du dernier fichier.
  Les secrets, generations et portes d'activation sont conserves.
- Les petits fichiers sont sauvegardes root-prives, sans dump documentaire.
  Un echec avant publication restaure l'etat precedent. La restauration refuse
  une reduction apres publication, car des placements reels peuvent exister.
  Les anciens installateurs du pilote ne doivent pas etre rejoues.
- Validation : `MYMAR_ROSTER_ACTIVATION_TEST=1 bash tools/deploy/tests/check-mymar-roster-activation.sh`.
  Fixture MySQL jetable, GET prives et cache Laravel ; controles d'idempotence,
  restauration, permissions et empreintes SQL/code avant/apres, sans POST.

### Replacement rapide MAR apres travaux

- Depuis le detail d'un RDV MAR affiche dans « Prendre un RDV » ou « Les RDV »,
  « Replacer le rendez-vous MAR » ouvre date, heure de Paris et technicien
  preselectionnes. La duree reelle MYMAR est conservee, sans arrondi ni nouveau
  choix de duree. Seuls les techniciens actifs, habilites MAR et relies sont proposes.
- L'action est reservee aux comptes internes de planning/gestion autorises.
  Les visites initiales restent en lecture seule. Le dossier doit etre encore
  en attente de visite apres travaux (16), avec un seul rendez-vous courant.
- GET prive `19847/v1/scheduled-bookings/{rdv}` : lecture ponctuelle et bornee du
  rendez-vous courant et de sa revision, sans email ni secret. La page normale
  continue d'afficher son cache, sans appel par rendez-vous.
- Commande idempotente `reschedule` sur le POST prive existant 19848 : controles
  Cofrac + occupations MAR a jour, exclusion du seul ancien RDV concerne,
  revalidation de revision sous verrou MYMAR, ancien RDV marque historique,
  insertion du nouveau, affectation et historique traces dans la meme transaction.
  Le statut MYMAR reste 16. Aucun dossier ni rendez-vous MAR n'est duplique dans
  Cofrac. Aucun changement de code, configuration ou schema de l'application MYMAR.
- Un conflit ou une disponibilite invérifiable bloque le replacement ; aucun
  forçage MAR n'est ajoute. Une reponse HTTP incertaine conserve sa reservation
  et sa reference. « Verifier la confirmation » lit le recu sans rejouer le POST.
  Un succes n'est affiche qu'apres reception du recu de commit MYMAR.
- Apres confirmation, rafraichissement borne du cache puis du calendrier courant,
  sans changer la vue ni la periode. Si la synchronisation echoue, le succes
  reste visible avec une indication de synchronisation en attente.
- Deploiement en trois etapes, sans reexecuter les installateurs initiaux :
  application puis paquet lecteur `php tools/deploy/prepare-mymar-reader-code-update.php`,
  puis paquet ecriture `php tools/deploy/prepare-mymar-reader-code-update.php --actions`.
  Chaque paquet exige la revision applicative commitee deja deployee. Son lanceur
  `update-code.sh --apply SHA256_DU_MANIFEST` ne remplace que le code du service
  concerne et redemarre son Apache/FPM isole, jamais Apache/PHP du site.
  Configuration, comptes SQL, droits et liaisons restent identiques. Controles GET
  uniquement ; retour automatique au code precedent en cas d'echec. Les autres
  operations MYMAR et les modes mail/SMS ne sont pas modifies.
- Validation isolee : `MYMAR_BOOKING_TEST=1 MYMAR_BOOKING_HTTP_TEST=1 MYMAR_ACTIONS_TEST=1 bash tools/deploy/tests/check-mymar-booking.sh`.
  Base synthetique MySQL 8, vrai Apache/FPM prive, idempotence, conflits,
  historique, rollback transactionnel et rollback de mise a jour des deux passerelles.

### Libelles des commentaires et ordre de saisie

- Les commentaires d'un compte externe affichent sa societe cliente ou
  delegataire, y compris dans les apercus et commentaires du planning. Les
  comptes internes gardent leur nom complet. Les auteurs existants, meme
  desactives, sont resolus sans reecriture des commentaires ni migration.
  Aucun auteur manquant n'est deduit de l'affectation actuelle du dossier.
  Les organisations sont chargees en lot, sans requete par commentaire.
- En creation interne et client, l'adresse, le code postal et la ville precedent
  l'email et le telephone du beneficiaire. Le RDV manuel presente egalement
  l'adresse avant le telephone. Les champs, droits et validations restent identiques.

### Nommage des rapports ALVEA au telechargement

- Migration additive : `2026_11_05_130000_add_organisation_report_download_naming`.
  Le nommage reste `standard` par defaut. La migration active `outcome_prefix`
  uniquement pour les organisations dont le nom ou la raison sociale est
  exactement ALVEA, ALVEA CEE ou ALVEA DELEGATAIRE (casse, accents et espaces ignores).
  Les autres variantes ne sont pas devinees : verifier leur fiche organisation.
- Le reglage reste administrable dans Clients et delegataires > Gerer >
  Nommage des rapports telecharges. Il suit l'organisation, pas son nom futur.
- Un rapport PDF lie au client ou delegataire configure utilise S, NS ou NV
  selon son propre avis, jamais selon l'etat du dossier ou un autre rapport.
  Le libelle initial Rapport de controle est remplace ; sans ce libelle, le
  prefixe est ajoute devant le titre existant. La reference et le beneficiaire
  sont conserves, avec les protections de nom de fichier existantes.
- Rapports natifs et archives avec reference de controle : meme regle pour les
  telechargements et le nom propose par l'apercu, quel que soit le compte autorise.
  Sans avis reconnu, le nom habituel reste utilise. Les documents libres et les
  pieces de lots sans avis explicite ne recoivent pas de prefixe deduit.
- Aucun fichier deplace ou renomme sur disque, aucun titre/rapport reecrit,
  aucun changement des droits, aucune notification ni appel API.

### Actualisation et recherche des RDV MAR

- Le rafraichissement borne du cache de lecture puis du calendrier est demande
  apres toute action MAR confirmee : premier placement, replacement et probleme
  RDV. Une synchronisation indisponible ne transforme pas un commit confirme en
  echec : le message demande d'attendre la synchronisation sans refaire le POST.
- La recherche de la page Les RDV accepte les origines Cofrac et MAR, avec
  filtres par technicien, prestation et dates. MAR est lu uniquement dans le
  cache local, par nom du beneficiaire, adresse, technicien et reference MYMAR.
  La periode synchronisee est toujours indiquee ; ce n'est pas une recherche
  dans tout l'historique MYMAR. Un cache indisponible n'empeche pas la recherche
  des RDV natifs et produit un avertissement explicite.
- Tri et pagination communs, sans charger tout l'historique natif. Seuls les
  RDV natifs de la page sont hydrates avec leurs relations et documents. Les
  resultats MAR ouvrent leur fiche MAR, jamais le modal d'un RDV natif.

### Preparation des factures/devis MYMAR et de la VT2

- Besoin confirme : le technicien consulte la facture avant sa visite ; ensuite
  l'equipe depose la VT2 dans Cofrac. La transmission confirmee a MYMAR devra
  faire passer le dossier en Depot. Le code et le schema MYMAR restent intacts.
- L'audit `tools/deploy/mymar/documents-audit` est preparatoire : lecture statique
  masquee de neuf sources, metadonnees de quatre tables et catalogue de statuts.
  Aucun fichier client, ligne de dossier/document/compte ou configuration secrete
  n'est lu. SQL READ ONLY avec limites de temps et controles de troncature.
  Aucun bootstrap MYMAR, appel HTTP, nouveau droit, upload ou changement d'etat.
- Les references documentaires et le statut Depot exact sont confirmes ci-dessous.
  La lecture technicien devra
  etre limitee a ses RDV, sans exposer de chemin public, et la transmission VT2
  devra conserver les protections de fichier, d'idempotence et de confirmation.

#### Resultat de l'audit documentaire du 5 novembre 2026

- Rapport valide : `cofrac2-mymar-documents-analysis-WkJ2CguW`, empreintes
  controlees. Source MYMAR inchangee ; aucun document ou dossier metier lu.
- Cible confirmee : statut 19, `DEPOT (solde)`, actif. Ne pas confondre avec
  20 `Depot fini (solde)` ou 29 `Probleme DEPOT (solde)`.
- `dossier_documents` contient `dossier_id`, `author_id`, `path`, `nom`,
  `description`, `is_public`, `is_validated`, `request_data` et les dates.
  Pas de colonne type VT2/facture/devis. La signification du champ texte
  `dossiers.facture` n'est pas une preuve qu'il reference un fichier.
- Le chemin standard du disque public est `storage/app/public`. Verification
  complementaire dans l'interface MYMAR, sans ouverture des fichiers : les liens
  documentaires pointent vers `/storage/uploads/<fichier>`. Le formulaire demande
  un nom libre et propose seulement un suffixe VT/Audit. Aucun type facture/devis
  structure. `dossiers.facture` sert aux marquages VT facture/VT payee/VT2 payee.
- Les quatre tables auditees sont InnoDB, sans trigger exporte dans le schema.
  `addDocument` insere la piece sans changer le statut. `changeStatusPost`
  peut envoyer des mails : ne pas appeler ce controleur pour la transmission VT2.
- La future passerelle doit confirmer dans une meme transaction l'insertion
  documentaire, le statut 19, l'historique avec auteur technique et le recu
  idempotent. Aucun succes annonce avant le commit ; une erreur ne doit pas
  laisser le dossier en Depot sans sa VT2 ni provoquer un renvoi automatique.
- Lecture facture/devis reservee au technicien actuellement affecte, avec
  revalidation MYMAR au telechargement ; aucun lien public ou droit sur toutes
  les pieces. Depot VT2 reserve a l'equipe interne autorisee, pas aux comptes
  client/delegataire ou technicien. Aucun nouveau droit active par cet audit.

#### Socle documentaire local, desactive

- `tools/deploy/mymar/documents` contient l'adaptateur isole et un journal SQL
  inactif dans la base d'integration. Aucune route, service, migration active,
  configuration ou ecriture de production n'est ajoutee. L'installation du
  transport prive, les ecrans et l'outbox restent a raccorder.
- Perimetre confirme : factures/devis de travaux uniquement, pas AMO/MAR,
  contrats, impots ou identites. Les noms ambigus sont refuses. Le classement
  est une selection conservatrice du libelle, pas une verification du contenu.
- La lecture recontrole l'affectation MYMAR et le compte technicien a chaque
  ouverture, sans URL source publique et sans recopier le dossier MYMAR.
- La VT2 utilise un PDF borne a 1 Gio, SHA-256, staging prive, reserve disque
  de 50 Gio et publication exclusive sans ecraser un fichier existant. Le gros
  controle du contenu precede le verrouillage SQL. La transaction lie la VT2,
  l'etat 19, l'historique et le recu de la demande ; repetition sans doublon,
  erreur tardive sans changement d'etat. Les fichiers orphelins eventuels restent
  conserves, jamais supprimes apres une confirmation incertaine.
- Les nouveaux comptes SQL lecteur/ecrivain seraient distincts de ceux du
  planning, initialement verrouilles, avec droits par colonnes verifies au runtime.
  Le schema doit rester InnoDB. Les triggers et champs obligatoires devront etre
  revalides par la preparation privilegiee avant toute ouverture.
- Limite historique a traiter avant activation : le disque MYMAR est public.
  `is_public=0` ne prouve pas une protection HTTP. Aucun nouveau droit n'est
  ouvert et aucun document client n'est copie par cette preparation locale.

### Telechargement des rapports par lot (6 novembre 2026)

- Dans l'espace client/delegataire, bouton « Telecharger les rapports d'un lot »
  sur les dossiers et le detail d'un lot. Selection explicite du numero complet,
  parmi les lots des dossiers accessibles ; la recherche partielle ne declenche
  jamais un export de plusieurs numeros voisins. Les homonymes exacts sont
  traites comme un meme numero de lot au sein du perimetre de l'organisation.
- L'export prend tous les PDF identifies comme rapports, natifs ou archives,
  pas seulement la page affichee et sans appliquer les autres filtres de liste.
  Toutes les versions partagees sont conservees. Factures, documents libres,
  visites techniques et documents de lot sans type rapport fiable sont exclus.
- Les droits de consultation, affectations, categories et audiences sont
  controles pendant la preparation, avant publication et au telechargement.
  Le ZIP est personnel : meme un autre compte de la meme organisation ne peut
  pas l'ouvrir. Un changement de contenu/acces impose une nouvelle preparation.
- Meme nom que le telechargement individuel, avec S/NS/NV selon la regle de
  l'organisation et l'avis propre au rapport. Suffixe numerique en cas de noms
  identiques. Aucun PDF original ni libelle SQL n'est renomme ou modifie.
- La preparation utilise la file `report-exports`, jamais `default` (emails).
  Apres le deploiement applicatif et la reouverture habituels, installer le seul
  worker prive :

  ```bash
  sudo bash /var/www/cofrac2/tools/deploy/configure-report-exports.sh --install
  sudo systemctl is-active cofrac2-report-exports.service
  ```

  Aucun mail, SMS, appel MYMAR ou placement de test. Aucun changement des
  services Apache/MySQL/PHP partages. Une fois installe, le worker est inclus
  dans la maintenance/reouverture V2 pour ne pas travailler pendant une migration.
- Extension PHP ZIP verifiee avant maintenance. Migration V2 ciblee
  `2026_11_06_120000_create_lot_report_exports_table`. Aucun nouveau package.
- Stockage dans `storage/app/private/report-exports`, dossiers 0700/fichiers
  0600, hors HTTP public. Generation serialisee par verrou fichier ; maximum
  2 000 rapports et 2 Gio de sources par ZIP, quota global 5 Gio et reserve
  libre 50 Gio. PDF ajoutes sans recompression pour limiter la charge CPU.
  Un manque d'espace refuse uniquement l'export, sans suppression de rapports.
- Expiration 4 h apres demande. Purge `reports:prune` programmee toutes les
  30 minutes et opportuniste avant une nouvelle demande/preparation. Verifier
  l'ordonnanceur Laravel habituel ; la commande peut aussi etre lancee seule.
  Elle ne supprime que les ZIP/manifestes temporaires et fichiers partiels
  reconnus. Les sources et les documents MYMAR sont intacts.
- Un rapport manquant est signale dans le suivi et `Informations.txt` ; une
  archive vide ou un faux PDF n'est pas publie. Une erreur n'est pas masquee
  par un message de succes. L'actualisation du suivi ne relance aucun export.

### Signalement terrain par le technicien (6 novembre 2026)

- Depuis une intervention mobile Cofrac ou lot rattachee a un dossier natif,
  « Signaler un probleme sur place » ouvre un formulaire compact : client absent,
  refus du rendez-vous, rendez-vous oublie, injoignable, acces impossible ou autre
  motif avec commentaire obligatoire pour « Autre ».
  Une photo JPEG/PNG/WebP est obligatoire pour valider ce signalement, pas pour
  consulter les documents ou realiser normalement une visite.
- Seul le technicien actuellement affecte peut le faire, sur un RDV planifie
  dont la fiche reste en prise de RDV/attente de visite. Aucun nouveau droit
  d'administration, changement de statut libre ou upload de rapport technique
  n'est accorde. Affectation, compte actif, role et etat sont reverifies sous
  verrou SQL apres le traitement de la photo. Un RDV deplace depuis l'ouverture
  du formulaire exige une nouvelle verification, y compris apres travail hors ligne.
- L'enregistrement atomique met le RDV et sa prestation en probleme RDV, ajoute
  un commentaire signe par le technicien et une photo de type document libre,
  conserve les consignes du planning, les horaires et l'historique precedents.
  L'horodatage est celui de reception serveur, pas une preuve certifiee de l'heure
  de prise de vue ou de la presence. Aucune geolocalisation appareil n'est collectee.
- Portee explicite, par defaut client uniquement, commune a la photo et au
  commentaire. Les notifications existantes suivent les droits, categories,
  preferences et adresses des destinataires, apres validation de la transaction.
  Aucun SMS, appel API, envoi de justificatif a un tiers ou notification imposee.
- Photo limitee a 10 Mio/12 megapixels, reduite au navigateur si possible, puis
  decodee et reencodee en JPEG prive (maximum 2000 pixels) avec suppression des
  metadonnees EXIF/GPS et des contenus annexes. Echec SQL ou reaffectation pendant
  le traitement : annulation des ecritures et nettoyage de la seule photo preparee.
- Une cle de requete rend la repetition d'un meme envoi sans doublon. La photo,
  le commentaire et les choix du formulaire peuvent etre gardes dans IndexedDB,
  separes par compte et RDV, avec validite de 24 h et nettoyage a la prochaine
  ouverture. Suppression locale apres confirmation ou action « Effacer le brouillon ».
  Un appareil sans stockage local disponible affiche un avertissement. Aucun envoi
  automatique au retour du reseau ; le technicien doit valider explicitement.
- Aucun schema, service ou package supplementaire. PHP GD est deja un prerequis
  du runtime. La premiere version excluait MYMAR ; son extension du 10 novembre
  est decrite ci-dessous et passe uniquement par la passerelle dediee.

Pour tester sans toucher a une intervention reelle : utiliser un compte
technicien de test actif, lui attribuer un dossier fictif avec une prestation
en attente de visite et un RDV planifie. Dans son espace mobile, ouvrir
`Planning technicien` puis le RDV, `Signaler un probleme sur place`, choisir
le motif, prendre une photo et valider. Verifier ensuite dans le dossier
interne le commentaire signe, la photo et le passage en probleme RDV. Ce test
effectue bien des ecritures et peut declencher les notifications autorisees :
le realiser sur une demo sans envois ou avec un dossier fictif sans destinataire.

### Retrait des documents par leur auteur client (9 novembre 2026)

- Dans le dossier du portail, un client peut supprimer uniquement les documents
  libres dont son propre compte est l'auteur. Une confirmation precede le retrait.
- Les droits de lecture et de depot, l'affectation de l'organisation et les
  categories accessibles restent requis. Un autre compte de la meme organisation
  ne peut pas supprimer la piece. Aucun acces supplementaire pour les delegataires.
- Les pieces internes, historiques, de lots, rapports, visites et justificatifs
  deja utilises pour un controle, une visite, un recontrole ou un suivi CAPCEE
  restent proteges. Le controle serveur s'applique aussi aux requetes directes.
- Retrait transactionnel sous verrou du dossier : fichier conserve, soft delete
  et trace privee avec l'auteur. Les etats, avis et facturations ne changent pas.
  Aucun mail/SMS n'est envoye. Aucun schema, droit stocke ou parametre a migrer.
- Les autorisations de retrait sont calculees uniquement pour les 15 documents
  de la page courante, avec un nombre constant de requetes.

### Creation sans doublon et societe MAR (10 novembre 2026)

- Les formulaires internes et clients refusent une creation si un dossier non
  supprime porte exactement le meme `service_id` et partage le telephone OU
  l'adresse complete normalises. Aucun rapprochement par nom ou famille de
  prestation : une fiche SAV reste distincte. Les dossiers annules/finalises
  restent controles ; les dossiers supprimes ne bloquent pas une recreation.
- Les numeros nationaux, sans zero initial et +33/0033 sont compares sans
  ponctuation ; plusieurs contacts separes restent distincts. Une localisation
  sur une commune seule n'est pas assimilee a une adresse de site identique.
- Le verrou de la fiche est pris dans la transaction de creation avant toute
  lecture des dossiers. La recherche utilise l'index de fiche existant et les
  seules coordonnees de contact, sans ajout de requete aux pages de listes.
  Aucun schema/backfill ni modification des doublons historiques n'est requis.
  Le message de refus ne divulgue aucune identite d'une autre organisation.
- Les demandes MAR affichent la societe, issue du lien `societe()` audite dans
  MYMAR (`dossiers.partenaire_id` vers `users.name`), sous le beneficiaire.
  La V2 accepte encore les anciens lecteurs/caches sans ce champ. Deployer la
  V2 puis le paquet cible de mise a jour du lecteur : seuls deux droits SELECT
  du lecteur sont etendus, avec restauration sur echec. Aucun code ou dossier
  MYMAR n'est modifie, aucun compte d'ecriture n'est elargi.
- Le 403 de la file globale des signalements reste attendu pour un compte Tech.
  Son explication indique le parcours depuis son propre rendez-vous ; les
  comptes planning/gerants/admins conservent la file globale, sans ouverture
  des signalements ni des decisions comptables aux techniciens.

### Signalements terrain MAR et portee imposee (historique du 10 novembre 2026)

Le changement automatique de statut decrit dans cette section est remplace
pour les nouveaux signalements par la decision administrative du 20 novembre,
documentee dans `technician-incidents.md`. Les anciens recus restent conserves.

- Pour Cofrac, la photo et le commentaire des nouveaux signalements sont toujours
  `Client uniquement` (et accessibles a l'equipe interne), jamais au delegataire.
  Aucun selecteur a remplir ; la valeur est imposee dans le service meme si un
  ancien formulaire transmet `internal` ou `shared`. Les droits et preferences
  de notification existants continuent a s'appliquer. Aucun historique reecrit.
- Pour un RDV MAR apres travaux, le technicien affecte peut signaler un probleme
  depuis son planning mobile ou les factures/devis. Motif et photo obligatoires,
  texte complementaire facultatif sauf `Autre`. Aucune ouverture de la file
  globale a un compte technicien, ni acces aux interventions d'un collegue.
- La preuve complete reste dans Cofrac, sans creer de dossier, rendez-vous ou
  document natif factice. Elle alimente la file commune des signalements et le
  suivi manuel du deplacement. Les clients/delegataires Cofrac n'obtiennent
  aucun acces a ces preuves MAR : leurs dossiers ne sont pas repliques.
- Une commande dediee `on_site_problem` demande uniquement `16 -> 15`
  (`RDV APT ATTENTE` vers `PB PRISE RDV APT`). La passerelle revalide sous verrou
  le RDV courant, l'affectation active et la revision source. Elle garde le RDV,
  son historique et la date de rappel precedente ; MYMAR recoit un motif court
  et une trace de l'acteur Cofrac. Aucun code applicatif MYMAR n'est modifie.
- Photo et commande sont enregistrees avant le POST. Apres une reponse inconnue,
  seules des lectures du recu sont autorisees, pas de renvoi automatique. Une
  reference unique par RDV protege la preuve. L'interface distingue conservation
  locale, transmission en attente, refus et confirmation effective de MYMAR.
  Aucun email/SMS ni notification MYMAR automatique dans ce parcours.
- Migration V2 ciblee `2026_11_10_120000_add_mymar_technician_incidents` :
  references natives optionnelles, identifiants source, photo privee et journal
  des decisions planning/comptables MAR. Un retour du schema est refuse si des
  preuves MAR existent. Ne pas supprimer cette table pour revenir au code ancien.
- Deployer le paquet applicatif puis les deux paquets de passerelle epingles a
  sa revision (`prepare-mymar-reader-code-update.php`, avec puis sans `--actions`).
  Ne pas tester un POST sur une vraie intervention pendant le deploiement.
  Les controles des paquets sont des GET uniquement ; les activations, mappings,
  mots de passe et modes mail/SMS restent conserves. Le lecteur gagne seulement
  les deux colonnes SELECT de societe documentees plus haut, pas le writer.

## Precontrole des comptes portail et organisations inactives

Le controle `production-runtime.php --check` distingue les comptes externes
utilisables des comptes rattaches a une organisation volontairement desactivee.
Ces derniers sont comptes dans `inactive_organisation_portal_accounts`, sans
modifier leur role, leur rattachement, leurs permissions, leur mot de passe ou
leur drapeau `portal_enabled`. Leur acces applicatif reste refuse par
`ClientAccess::active()` et ne compte pas dans `enabled_external_accounts`.

Une organisation inactive ne dispense jamais des controles de structure : role
externe, absence de droits administrateur, organisation existante et type
client/delegataire valide restent obligatoires. Un compte mal rattache bloque
toujours le deploiement avant maintenance. Le controle ne reactive aucun compte
et ne corrige aucune donnee de production automatiquement.

## Decisions de signalement et Global+ (20 novembre 2026)

Les nouveaux signalements gardent le statut courant dans Cofrac comme MYMAR.
L'admin ou gerant choisit ensuite le statut depuis la file des signalements,
avec note et traitement planning independants du suivi comptable. Aucun ancien
dossier ni recu n'est reinterprete, aucune facture n'est generee.

Deployer l'application puis les deux passerelles de code epinglees a sa revision.
Le lecteur et le writer doivent annoncer `incident_status_review=true` et
repondre a la nouvelle lecture de contexte. Le controle de mise a jour utilise
un identifiant inexistant et uniquement GET ; aucun POST de validation sur un
vrai dossier. Les preuves restent deposables si le writer est desactive ou
pendant une mise a jour partielle, mais la decision MAR est alors refusee.
Aucun nouveau droit SQL ni migration de schema pour ce lot.

Global+ suit seulement le changement de technicien, de date/heure de debut et
les transitions depuis RDV ATTENTE VISITE vers probleme ou annulation. Une
confirmation individuelle ou globale (selection filtree, toutes pages, maximum
1000) signifie travail termine manuellement sur Global+, pas simple lecture.
Les versions sont reverifiees sous verrou ; aucun envoi API ou mail ajoute.

Les diagnostics operateur du 20 novembre retrouvent la revision `0bcf5a1e`,
des services actifs, aucun OOM ni 5xx dans les journaux examines autour du
19 novembre 18h39 Paris. Cela ne prouve pas l'absence de requetes bloquees.
Le pool PHP est limite a 4 enfants et le disque a 95% (94 Go disponibles).
La collecte MySQL a ete interrompue a 2 secondes sur les metadonnees, le journal
lent etant desactive. La cause historique reste non etablie : pas de restart,
purge, nouvel index ou changement de limites applique sans preuve complementaire.

## Coherence des reports Global+ et droits planning (23 novembre 2026)

Le choix du statut dans les signalements reprend les droits existants des fiches
dossier : admin, gerant et planning internes actifs, sans droits comptables
supplementaires. Les techniciens et comptes externes restent exclus. Les preuves,
notes, suivi planning et comptabilite restent independants, y compris pour MAR.

Une replanification finalise aussi l'instantane Global+ avec le statut reel de
la prestation. Les changements de statut ou de duree hors des quatre declencheurs
actualisent seulement un report deja en attente ; ils n'en creent jamais un.
Les anciens instantanes incoherents affichent l'etat courant en lecture seule,
sans retoucher l'historique « avant ». A la confirmation explicite, l'instantane
affiche est audite avec conservation de l'ancien « apres » si necessaire.

Les confirmations individuelle et globale comparent aussi une empreinte de
l'etat courant, pas seulement le numero de version. Une ancienne page ou selection
doit etre rechargee si cet etat a change. Les anciens jetons globaux v1 ne sont
plus acceptes. Les historiques deja confirmes ne sont pas reinterpretes.

Ce correctif est applicatif uniquement : aucune nouvelle migration, mise a jour
de passerelle, reprise automatique de dossiers ou modification de service.

## Filtres et correction d'affectation (25 novembre 2026)

Global+ ajoute la transition PRISE DE RDV vers RDV ATTENTE VISITE, uniquement
avec un rendez-vous actif lie. Les imports sans acteur planning ne produisent
pas de notifications. Le filtre par fiche et ses compteurs couvrent toutes les
pages et restreignent aussi la confirmation globale. Ils ne modifient pas les
preferences ni la pastille commune. Les fiches volontaires restent accessibles.
Les lignes sont actualisees par GET toutes les 30 secondes ; aucune ecriture
automatique, remplacement pendant une confirmation cochee ou reprise des anciens
dossiers. Un changement ulterieur garde les controles de version et d'empreinte.

Les filtres du registre proposent les fiches et societes presentes dans le statut
consulte, avec conservation des options selectionnees meme devenues vides. Les
listes multiples se repositionnent a l'ouverture du clavier mobile au lieu de se
fermer ; un premier toucher n'impose plus l'ouverture du clavier.

En RDV VISITE, une correction explicite du technicien est possible depuis la
fiche, avec motif, confirmation et journal prive. Horaires, etat, satisfaction,
pieces et preuve de visite restent intacts. Ce parcours ne replanifie pas et
n'envoie aucun message. Les controles deja soumis, valides ou lies a un rapport
Capcee ne sont pas modifiables ainsi ; aucun contournement des verrous techniques.
Les rendez-vous MAR restent geres par leurs parcours dedies.
