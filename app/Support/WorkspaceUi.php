<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Presentation only: this catalogue never grants access or builds navigation links. */
final class WorkspaceUi
{
    public static function forRoute(?string $route): array
    {
        $area = match (true) {
            Str::is('planner.appointment-changes*', $route ?? '') => 'appointment-changes',
            Str::is('planner.incidents*', $route ?? '') => 'incidents',
            Str::is(['profile', 'profile.*'], $route ?? '') => 'profile',
            Str::is('client.lots*', $route ?? '') => 'client-lots',
            Str::is('client.team.*', $route ?? '') => 'client-team',
            Str::is('client.*', $route ?? '') => 'client-dossiers',
            Str::is('v2.dossiers.*', $route ?? '') => 'dossiers',
            Str::is(['planner.book*', 'planner.replace*', 'manager.replace*'], $route ?? '') => 'booking',
            Str::is(['*.lots*'], $route ?? '') => 'lots',
            Str::is(['*.tracking*', '*.appointments*', 'tech.*'], $route ?? '') => 'planning',
            Str::is(['*.clients*', '*.delegataires*'], $route ?? '') => 'clients',
            Str::is('*.mail-*', $route ?? '') => 'mail',
            Str::is('*.services*', $route ?? '') => 'services',
            Str::is('*.users*', $route ?? '') => 'users',
            Str::is('admin.performance.*', $route ?? '') => 'performance',
            Str::is('admin.settings*', $route ?? '') => 'settings',
            default => 'dashboard',
        };

        [$label, $tone, $icon, $steps] = match ($area) {
            'appointment-changes' => ['RDV modifiés', 'ochre', 'tracking', [
                ['Comparer', 'Retrouvez la première version non reportée et le dernier créneau ou technicien choisi.'],
                ['Reporter', 'Mettez à jour Global+ manuellement. Le CRM ne transmet rien automatiquement.'],
                ['Valider', 'Marquez la version affichée comme reportée. Une nouvelle modification réactive son indicateur.'],
            ]],
            'incidents' => ['Signalements techniciens', 'ochre', 'alert', [
                ['Vérifier', 'Retrouvez le motif, la photo et l’heure de chaque signalement sur place.'],
                ['Traiter', 'Contactez la société puis renseignez le suivi planning. Ce suivi ne change pas le statut du dossier.'],
                ['Suivre le déplacement', 'La comptabilité décide séparément si le déplacement doit être facturé. Aucune facture n’est créée automatiquement.'],
            ]],
            'profile' => ['Mon profil', 'cyan', 'users', [
                ['Mes informations', 'Retrouvez votre identité, votre adresse de connexion et votre organisation.'],
                ['Sécuriser mon compte', 'Modifiez votre mot de passe avec votre mot de passe actuel.'],
                ['Mes notifications', 'Choisissez les événements pour lesquels recevoir un email, uniquement sur les dossiers auxquels vous avez accès.'],
            ]],
            'dossiers' => ['Les dossiers', 'blue', 'dossiers', [
                ['Retrouver', 'Choisissez un état ou recherchez un client, une référence ou une adresse.'],
                ['Consulter', 'Ouvrez le dossier pour retrouver ses prestations, rendez-vous et documents.'],
                ['Faire avancer', 'Les actions de suivi dépendent de l’état de chaque prestation. Vérifiez la visibilité des pièces et commentaires partagés.'],
            ]],
            'booking' => ['Prendre un RDV', 'teal', 'book', [
                ['Choisir le dossier', 'Sélectionnez un dossier à placer ou ouvrez un lot. Le mode téléphone se traite sans déplacement.'],
                ['Comparer les créneaux', 'Pour une visite physique, sélectionnez un technicien puis un créneau proposé. La carte aide à vérifier le trajet.'],
                ['Confirmer', 'Vérifiez les informations avant de placer le rendez-vous. Les actions complémentaires sont proposées après confirmation.'],
            ]],
            'planning' => ['Planning et rendez-vous', 'teal', 'planning', [
                ['Sélectionner', 'Choisissez les techniciens et la période à consulter.'],
                ['Ouvrir le rendez-vous', 'Cliquez sur un rendez-vous pour consulter ses informations, son adresse et ses documents.'],
                ['Intervenir', 'Les actions disponibles dans le détail dépendent de vos droits et de l’état du rendez-vous.'],
            ]],
            'lots' => ['Les lots', 'ochre', 'lots', [
                ['Importer', 'Ajoutez le fichier du lot et définissez son client, sa prestation et ses objectifs.'],
                ['Vérifier', 'Corrigez ou excluez les lignes signalées avant de confirmer l’import.'],
                ['Suivre', 'Ouvrez une carte pour suivre les dossiers, les documents et les résultats physiques ou téléphoniques.'],
            ]],
            'clients' => ['Clients et délégataires', 'cyan', 'delegataires', [
                ['Identifier le client', 'Un client classique ou un délégataire peut être affecté à un dossier ou à un lot.'],
                ['Gérer les accès', 'Les comptes externes sont distincts de votre équipe interne. Leurs droits se règlent dans la fiche client.'],
                ['Partager avec soin', 'Les documents et commentaires internes ne sont pas destinés aux comptes externes.'],
            ]],
            'mail' => ['Mails', 'cyan', 'mail', [
                ['Configurer l’expéditeur', 'Renseignez le compte d’envoi et son identité.'],
                ['Préparer le modèle', 'Rédigez le contenu et utilisez les variables pour personnaliser vos messages.'],
                ['Vérifier l’aperçu', 'Contrôlez le rendu avant utilisation. Un modèle enregistré n’est pas un mail envoyé.'],
            ]],
            'services' => ['Prestations', 'slate', 'services', [
                ['Retrouver', 'Recherchez une prestation par son nom ou son type.'],
                ['Configurer', 'Les durées et habilitations interviennent dans la prise de rendez-vous.'],
                ['Vérifier', 'Contrôlez les informations avant d’enregistrer une modification.'],
            ]],
            'users' => ['Équipe interne', 'slate', 'users', [
                ['Retrouver une personne', 'Filtrez par nom ou par rôle. Les clients externes sont gérés dans Clients et délégataires.'],
                ['Définir le rôle', 'Attribuez uniquement les accès nécessaires à la personne.'],
                ['Préparer le planning', 'Vérifiez l’adresse, les prestations et les disponibilités des techniciens.'],
            ]],
            'performance' => ['Télémétrie', 'slate', 'tracking', [
                ['Démarrer', 'Lancez une capture pendant que la lenteur peut être reproduite. La collecte s’arrête automatiquement.'],
                ['Mesurer', 'Reproduisez le parcours dans un autre onglet ou lancez le test rapide en lecture seule.'],
                ['Comparer', 'Actualisez les résultats. Comparez le P95, le nombre d’appels, les codes HTTP et le temps SQL.'],
            ]],
            'settings' => ['Paramètres', 'slate', 'settings', [
                ['Repérer les manques', 'Les notifications du menu signalent les valeurs attendues mais non renseignées.'],
                ['Configurer', 'Vérifiez l’environnement ciblé avant de modifier une connexion externe.'],
                ['Enregistrer', 'Les valeurs saisies ici sont prioritaires sur la configuration du serveur.'],
            ]],
            'client-team' => ['Mon équipe', 'teal', 'users', [
                ['Créer un accès', 'Ajoutez un collaborateur et communiquez-lui son mot de passe temporaire par un canal sécurisé.'],
                ['Choisir les droits', 'Cochez les catégories accessibles puis les actions autorisées. Seuls vos propres droits sont proposés.'],
                ['Suspendre', 'Ouvrez Gérer l’accès, choisissez Désactivé et enregistrez. Les dossiers sont conservés.'],
            ]],
            'client-dossiers' => ['Mes dossiers', 'blue', 'dossiers', [
                ['Retrouver', 'Consultez les dossiers affectés à votre compte.'],
                ['Consulter', 'Les informations et pièces partagées sont accessibles depuis le détail.'],
                ['Répondre', 'En cas de non-conformité, ouvrez la prestation concernée pour transmettre les éléments demandés, selon vos droits.'],
            ]],
            'client-lots' => ['Mes lots', 'ochre', 'lots', [
                ['Retrouver', 'Consultez les lots affectés à votre compte.'],
                ['Suivre', 'Ouvrez un lot pour consulter son avancement et ses dossiers.'],
                ['Consulter les résultats', 'Les suivis physiques et téléphoniques sont séparés lorsque le lot est hybride.'],
            ]],
            default => ['Tableau de bord', 'slate', 'dashboard', [
                ['Se repérer', 'Le menu regroupe vos outils selon votre rôle. Chaque rubrique conserve sa couleur et son pictogramme.'],
                ['Traiter', 'Utilisez les rubriques accessibles dans votre menu pour organiser le suivi des inspections et les rendez-vous.'],
                ['Suivre', 'Les lots regroupent les dossiers importés. Les pastilles rouges du menu signalent les éléments à suivre.'],
            ]],
        };

        return compact('area', 'label', 'tone', 'icon', 'steps');
    }

    public static function status(string $key): array
    {
        return match ($key) {
            'pending' => ['book', 'À planifier'],
            'problem' => ['alert', 'À résoudre'],
            'awaiting_visit' => ['planning', 'Visite programmée'],
            'visited' => ['check', 'À traiter après visite'],
            'rt_control' => ['search', 'Contrôle interne'],
            'non_compliant' => ['alert', 'Réponse du client attendue'],
            'recontrol' => ['search', 'Éléments à revérifier'],
            'report' => ['document', 'Rapport finalisé'],
            'invoiced' => ['check', 'Facturation effectuée'],
            'cancelled' => ['close', 'Dossier annulé'],
            'unknown' => ['trash', 'Suppression réversible'],
            'all' => ['dossiers', 'Vue d’ensemble'],
            default => ['dossiers', 'État à vérifier'],
        };
    }
}
