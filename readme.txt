=== EventShare ===
Tags: events, calendar, carpooling, expenses
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.2.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Calendrier associatif, inscriptions, covoiturage et partage des frais pour les clubs.

== Description ==

EventShare permet aux membres de proposer des événements, de s’inscrire, d’organiser le covoiturage, de discuter et de partager les frais. Le covoiturage et le partage des frais sont facultatifs selon l’événement. Les notifications sont configurables dans l’administration.

Cette version bêta est destinée à des essais sur un site WordPress de test. L’interface est en français.

== Installation ==

1. Dans Extensions > Ajouter une extension > Téléverser une extension, choisir le ZIP puis activer EventShare.
2. Ajouter le shortcode [eventshare_calendar] dans une page, puis publier la page.
3. Vérifier les réglages dans Sorties > Réglages EventShare.

== External services ==

Les cartes s’appuient sur OpenStreetMap. L’affichage de la carte peut charger une carte intégrée ou des tuiles depuis ses serveurs et transmettre l’adresse IP du visiteur ainsi que la zone de carte demandée.
Politique de confidentialité : https://osmfoundation.org/wiki/Privacy_Policy
Conditions : https://osmfoundation.org/wiki/Terms_of_Use

Les liens de recherche et d’itinéraire ouvrent Google Maps avec le lieu demandé. Lorsqu’un lien court Google Maps est renseigné dans un formulaire de rendez-vous, le site peut contacter Google pour le résoudre.
Confidentialité : https://policies.google.com/privacy
Conditions : https://maps.google.com/help/terms_maps/

== Changelog ==

= 1.2.2 =
* Navigation par onglets sous une seule entrée Sorties, selon les permissions WordPress.

= 1.2.1 =
* Carte intégrée pour les liens Google Maps avec coordonnées dans le chemin de recherche ou de lieu.

= 1.2.0 =
* Objet, titre et introduction des annonces avec {titre} et {site}. Historique et propositions d’évolutions.
* Onglets et accès directs sous Sorties, valeur par défaut de participation et alerte de redirection des notifications.
* Inscription interne facultative pour l’organisateur, lien externe ou événement informatif. Choix dans le formulaire du calendrier et sur la fiche.
* Désactivation effective du transport. Protection des données lors des changements de mode.
* Description encadrée avant les réponses, émojis, gras, italique, souligné, liens et boutons.

= 1.1.13 =
* Présentation commune des notifications, annonce de sortie personnalisable et aperçu à l’adresse d’administration.

= 1.1.12 =
* Préférence de réception des notifications dans Mon profil.
* Numéro de version installé dans Réglages EventShare.

= 1.1.11 =
* Ouverture des formulaires de sortie et de lieu depuis toute page publiée contenant le calendrier EventShare.

= 1.1.10 =
* Export iCalendar et ouverture de Google Agenda avec le rendez-vous prérempli.
* Pavé Rendez-vous adapté aux sorties sur plusieurs jours et aux écrans étroits.
* Participation fixe facultative, avec réglage par catégorie et confirmation manuelle des règlements.
* Aides en français dans le panneau d’administration.

= 1.1.9 =
* Notifications par type et mode test.
* Fil de discussion et compteurs de caractères.
* Invités rattachés au membre qui les invite pour les places, les présences et les frais.
