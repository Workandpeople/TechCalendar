<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Confidentialité · Tech Calendar</title>
    <style>
        :root { color-scheme: light; --ink: #2f4048; --muted: #64717a; --paper: #f6f1e7; --line: #dce3e6; }
        * { box-sizing: border-box; } body { margin: 0; background: linear-gradient(135deg, var(--paper), #e8f3fc); color: var(--ink); font: 17px/1.7 Georgia, serif; }
        main { max-width: 850px; margin: 50px auto; padding: 35px; background: white; border: 1px solid var(--line); border-radius: 22px; }
        h1, h2 { line-height: 1.25; } h1 { font-size: 2.2rem; } h2 { margin-top: 2rem; font-size: 1.3rem; }
        .brand, time { color: var(--muted); } a { color: #1648b6; } @media (max-width: 600px) { main { margin: 15px; padding: 24px; } h1 { font-size: 1.8rem; } }
    </style>
</head>
<body><main>
    <p class="brand">Genius Contrôle · Tech Calendar</p>
    <h1>Confidentialité de l’application mobile</h1>
    <p><time datetime="2026-11-27">Mise à jour : 27 novembre 2026</time></p>
    <p>Tech Calendar est une application professionnelle destinée aux techniciens disposant d’un compte fourni par leur organisation. Elle permet de consulter leurs rendez-vous Cofrac et MAR, les documents autorisés et de transmettre des pièces ou un signalement de passage.</p>
    <h2>Données utilisées</h2>
    <p>L’application utilise les informations du compte professionnel, les horaires et coordonnées des interventions affectées au technicien, ainsi que les documents, photos et commentaires volontairement transmis. Les identifiants de connexion sont envoyés au CRM par HTTPS. Les droits d’accès et l’affectation sont vérifiés par le serveur.</p>
    <h2>Autorisations du téléphone</h2>
    <p>La caméra est utilisée uniquement à la demande du technicien pour prendre une photo. L’accès à un fichier ou à une photo existante passe par le sélecteur du téléphone. L’application ne parcourt pas la photothèque en arrière-plan et ne collecte pas la position du téléphone en arrière-plan. L’ouverture d’un itinéraire transmet l’adresse choisie à l’application GPS sélectionnée.</p>
    <h2>Notifications</h2>
    <p>Avec votre autorisation, Firebase Cloud Messaging de Google et le service APNs d’Apple acheminent les notifications à l’aide d’un identifiant technique du téléphone. Le texte des notifications ne contient ni nom de bénéficiaire ni adresse d’intervention. Les notifications peuvent être désactivées depuis le profil ou les réglages du téléphone.</p>
    <h2>Stockage et fonctionnement hors ligne</h2>
    <p>Le téléphone conserve un cache du planning pour une consultation hors ligne limitée à 24 heures. Les jetons de connexion et identifiants mémorisés sont placés dans le stockage sécurisé du système. Une déconnexion explicite efface la session et les données locales de planning. Les données de l’ancien serveur ne sont pas réutilisées lors du passage au CRM actuel.</p>
    <h2>Destinataires et conservation</h2>
    <p>Les données professionnelles sont traitées par l’organisation responsable du CRM selon les droits attribués à chaque compte. Une photo de signalement est visible au client concerné et à l’équipe interne, pas aux délégataires. Un document libre ajouté depuis le mobile est privé par défaut. Les durées de conservation des dossiers et documents sont définies par cette organisation selon son activité et ses obligations. Les données ne sont pas utilisées à des fins publicitaires.</p>
    <h2>Compte de démonstration</h2>
    <p>Le compte dédié à la vérification des stores affiche uniquement des exemples clairement signalés comme fictifs. Il ne permet pas d’accéder aux dossiers réels. Les signalements de démonstration ne sont ni conservés au dossier ni envoyés aux équipes opérationnelles.</p>
    <h2>Contact et exercice des droits</h2>
    <p>Pour une demande d’accès, de rectification, de suppression ou de désactivation du compte, contactez l’administrateur de votre organisation. Le support technique peut être joint à <a href="mailto:contact@lucas-dinnichert.fr">contact@lucas-dinnichert.fr</a> pour orienter votre demande.</p>
</main></body></html>
