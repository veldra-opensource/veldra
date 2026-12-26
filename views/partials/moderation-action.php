<?php

declare(strict_types=1);

/**
 * Libellé lisible d'une action du journal.
 *
 * Les actions sont stockées sous forme de constantes (`torrent.approved`) :
 * c'est ce qui permet de les filtrer et de les compter. Les afficher telles
 * quelles donne un écran écrit pour la base plutôt que pour qui le lit.
 *
 * Partagé entre l'accueil de la modération, la file de validation et le
 * journal : trois endroits montrent les mêmes décisions, ils doivent les nommer
 * de la même façon.
 *
 * Une action inconnue s'affiche telle quelle plutôt que d'être masquée — une
 * décision non traduite doit rester lisible, et son absence ici se voit.
 *
 * @var string $action
 */

$libelles = [
    'torrent.approved' => 'Torrent mis en ligne',
    'torrent.title_renamed' => 'Titre corrigé à la main',
    'torrent.exclusive_ended' => 'Exclusivité terminée (délai écoulé)',
    'torrent.sheet_recap_sent' => 'Récapitulatif de fiches envoyé à l\'auteur',
    'torrent.sheet_source_aligned' => 'Source de la fiche alignée sur le titre',
    'torrent.rejected' => 'Torrent refusé',
    'torrent.auto_approved_after_seed' => 'Torrent validé automatiquement après mise en seed',
    'torrent.auto_rejected' => 'Torrent refusé automatiquement (sans seed)',
    'torrent.removed' => 'Torrent retiré',
    'torrent.reopened' => 'Torrent remis en attente après refus',
    'comment.deleted' => 'Commentaires supprimés',
    'torrent.freeleech_on' => 'Freeleech posé',
    'torrent.freeleech_off' => 'Freeleech retiré',
    'torrent.freeleech_auto_on' => 'Freeleech automatique posé',
    'torrent.freeleech_auto_off' => 'Freeleech automatique levé',
    'warning.issued' => 'Avertissement donné',
    'warning.revoked' => 'Avertissement levé',
    'restriction.set' => 'Restriction modifiée',
    'user.access_reset' => 'Code de récupération émis',
    'totp.enabled' => 'Double authentification activée',
    'ban.module' => 'Module interdit',
    'ban.module_removed' => 'Interdiction de module levée',
    'role.changed' => 'Rôle principal changé',
    'role.secondary_granted' => 'Rôle secondaire accordé',
    'role.secondary_revoked' => 'Rôle secondaire retiré',
    'forum.pinned' => 'Sujet épinglé',
    'forum.unpinned' => 'Sujet désépinglé',
    'forum.locked' => 'Sujet verrouillé',
    'forum.unlocked' => 'Sujet déverrouillé',
    'forum.moved' => 'Sujet déplacé',
    'forum.topic_deleted' => 'Sujet supprimé',
    'forum.post_deleted' => 'Message du forum supprimé',
    'bonus.granted' => 'Points bonus accordés',
    'bonus.granted_many' => 'Points bonus collectifs',
    'settings.changed' => 'Paramètre modifié',
    'announcement.published' => 'Annonce publiée',
    'announcement.activated' => 'Annonce réactivée',
    'announcement.hidden' => 'Annonce masquée',
    'announcement.deleted' => 'Annonce supprimée',
    'report.handled' => 'Signalement traité',
    'report.rejected' => 'Signalement écarté',
    'support.handled' => 'Demande d’aide traitée',
    'support.rejected' => 'Demande d’aide écartée',
    'team.request_accepted' => 'Demande de team acceptée',
    'team.request_refused' => 'Demande de team refusée',
    'maintenance.enabled' => 'Maintenance activée',
    'maintenance.disabled' => 'Maintenance levée',
    'counters.rebuilt' => 'Compteurs reconstruits',
    'cache.cleared' => 'Cache vidé',
];

echo e($libelles[$action] ?? $action);
