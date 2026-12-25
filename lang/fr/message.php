<?php

/*
|--------------------------------------------------------------------------
| Lignes de traduction de l'application
|--------------------------------------------------------------------------
|
| Ce fichier contient toutes les chaînes de traduction personnalisées
| utilisées par l'application. Cela inclut les libellés, onglets, sections,
| textes des boutons et notifications pour les paramètres du site et les
| pages associées.
|
| Chaque clé correspond à un texte lisible dans l'interface utilisateur (UI).
| Ces chaînes sont destinées à être facilement traduites dans plusieurs langues.
|
*/

return [

    // Onglets
    'site_tab' => 'Site',
    'logins_tab' => 'Connexions',
    'features_tab' => 'Fonctionnalités',
    'email_clients_tab' => 'Clients Email',
    'payment_gateways_tab' => 'Passerelles de Paiement',

    // Sections
    'information_section' => 'Informations',
    'logo_section' => 'Logo',
    'miscellaneous_section' => 'Divers',
    'github_section' => 'GitHub',
    'google_section' => 'Google',

    // Paramètres du site
    'site_name' => 'Nom du Site',
    'site_url' => 'URL du Site',
    'site_description' => 'Description',
    'site_logo' => 'Logo',
    'site_theme' => 'Thème',
    'site_timezone' => 'Fuseau Horaire',
    'site_date_format' => 'Format de Date',
    'site_time_format' => 'Format de l’Heure',
    'site_currency' => 'Devise',
    'site_language' => 'Langue',
    'source_url' => 'Adresse du code source',
    'source_url_helper' => 'Destination du lien « Source code » dans le pied de page du site. Laissez vide pour le code officiel. Si vous avez modifié le code de Press by C, sa licence vous demande de proposer votre version aux visiteurs ici.',

    // Connexion sociale
    'client_id' => 'ID Client',
    'client_secret' => 'Clé Secrète',
    'redirect_uri' => 'URI de Redirection',

    // Fonctions activables
    'enable_member_accounts' => 'Comptes membres',
    'member_accounts_helper' => 'Les visiteurs gèrent leur compte et leurs abonnements.',
    'enable_analytics' => 'Statistiques du site',
    'analytics_helper' => 'Compte les pages vues sans cookies. Do Not Track est respecté.',
    'enable_registration' => 'Activer l’Enregistrement',
    'enable_social_login' => 'Activer la Connexion Sociale',
    'social_login_helper' => 'Un fournisseur apparaît à la connexion une fois ses clés saisies.',
    'enable_magic_link' => 'Activer la Connexion par Lien Magique',
    'not_in_plan' => 'Non inclus dans votre offre',
    'enable_billing' => 'Activer la Facturation Stripe',
    'billing_toggle_helper' => 'Tarifs et paiement. Les abonnements existants continuent.',
    'enable_blog' => 'Activer le Blog',
    'enable_newsletter' => 'Activer la Newsletter',
    'enable_contact_forms' => 'Activer les Formulaires de Contact',
    'enable_public_search' => 'Activer la Recherche Publique',
    'enable_dark_mode' => 'Activer le Mode Sombre',
    'enable_email_verification' => 'Vérification Email Requise',
    'enable_two_factor_auth' => 'Activer l’Authentification à Deux Facteurs',
    'email_sending' => 'Activer l’Envoi d’Emails',
    'maintenance_mode' => 'Mode Maintenance',

    // Paramètres Email
    'email_client_name' => 'Nom du Client Email',
    'from_address' => 'Adresse Expéditeur',

    // Mailgun
    'mailgun_domain' => 'Domaine Mailgun',
    'mailgun_api_key' => 'Clé API Mailgun',
    'mailgun_endpoint' => 'Point de Terminaison Mailgun',

    // Resend
    'resend_api_key' => 'Clé API Resend',

    // Postmark
    'postmark_api_key' => 'Clé API Postmark',

    // Stripe
    'billing_currency_section' => 'Devise de facturation',
    'billing_currency_helper' => 'Toutes les passerelles facturent les plans dans cette devise.',
    'billing_currency' => 'Devise',
    'stripe_section_helper' => 'Paiements par carte dans le monde entier.',
    'enable_stripe' => 'Accepter les paiements avec Stripe',
    'paystack_section_helper' => 'Cartes, virements, USSD et mobile money, surtout en Afrique.',
    'enable_paystack' => 'Accepter les paiements avec Paystack',
    'paystack_public_key' => 'Clé publique',
    'paystack_secret_key' => 'Clé secrète',
    'webhook_url_helper' => 'URL du webhook : :url',
    'blog_toggle_helper' => 'Articles, catégories, étiquettes et pages du blog.',
    'newsletter_toggle_helper' => 'Formulaires d\'inscription à la newsletter sur le site, et envoi des newsletters aux abonnés.',
    'contact_forms_toggle_helper' => 'Formulaires de contact sur les pages du site.',
    'public_search_toggle_helper' => 'Permet aux visiteurs de chercher sur le site.',
    'dark_mode_toggle_helper' => 'Les visiteurs peuvent passer le site en thème sombre.',
    'storage_tab' => 'Stockage',
    'storage_uploads_section' => 'Fichiers envoyés',
    'storage_uploads_helper' => 'Ce serveur, ou un bucket Amazon S3, Cloudflare R2 ou compatible S3.',
    'storage_cloud_enabled' => 'Stocker les nouveaux fichiers dans le bucket cloud',
    'storage_now_cloud' => 'Les nouveaux fichiers vont dans le bucket. Les privés restent ici.',
    'storage_now_server' => 'Les nouveaux fichiers vont sur ce serveur.',
    'storage_bucket_section' => 'Bucket cloud',
    'storage_bucket_helper' => 'Utilisez un jeton d\'API en lecture et écriture sur un bucket.',
    'storage_provider' => 'Fournisseur',
    'storage_bucket' => 'Nom du bucket',
    'storage_r2_account' => 'ID de compte Cloudflare',
    'storage_r2_account_helper' => '32 caractères, sur la page d\'accueil R2.',
    'storage_region' => 'Région',
    'storage_endpoint' => 'URL du point de terminaison',
    'storage_endpoint_helper' => 'L\'adresse de l\'API S3 de votre fournisseur.',
    'storage_key' => 'ID de clé d\'accès',
    'storage_secret' => 'Clé d\'accès secrète',
    'storage_public_url' => 'URL publique',
    'storage_public_url_r2_helper' => 'L\'adresse r2.dev du bucket ou un domaine personnalisé relié.',
    'storage_public_url_helper' => 'CDN ou domaine facultatif ; le bucket doit être lisible publiquement.',
    'storage_path_style' => 'Utiliser des adresses de type chemin',
    'storage_path_style_helper' => 'Nécessaire pour MinIO et certains autres services.',
    'storage_test' => 'Tester la connexion',
    'storage_test_passed' => 'Connecté : un fichier de test a été écrit, lu puis supprimé.',
    'storage_test_failed' => 'Le bucket n\'a pas pu être utilisé',
    'logging_tab' => 'Journalisation',
    'zinalog_helper' => 'Envoyez les erreurs de ce site à votre propre serveur Zinalog.',
    'zinalog_enabled' => 'Envoyer les erreurs à Zinalog',
    'zinalog_enabled_helper' => 'Les erreurs restent aussi dans le journal de ce serveur. Les mots de passe, clés et données personnelles sont retirés avant l\'envoi.',
    'zinalog_url' => 'Adresse du serveur',
    'zinalog_url_helper' => 'L\'adresse de votre tableau de bord Zinalog.',
    'zinalog_api_key' => 'Clé API',
    'zinalog_api_key_helper' => 'Créez-en une sous API Keys dans Zinalog.',
    'zinalog_service' => 'Nom du service',
    'zinalog_service_helper' => 'Le nom de ce site dans Zinalog. Son domaine si ce champ est vide.',
    'zinalog_level' => 'Éléments à envoyer',
    'zinalog_level_error' => 'Erreurs',
    'zinalog_level_warning' => 'Erreurs et avertissements',
    'zinalog_level_info' => 'Erreurs, avertissements et informations',
    'zinalog_test' => 'Envoyer une erreur de test',
    'zinalog_test_incomplete' => 'Saisissez d\'abord l\'adresse du serveur et la clé API',
    'zinalog_test_passed' => 'Zinalog a enregistré l\'erreur de test',
    'zinalog_test_passed_helper' => 'Cherchez « Test error from Press by C » dans votre tableau de bord Zinalog.',
    'zinalog_test_failed' => 'Zinalog n\'a pas enregistré l\'erreur de test',
    'zinalog_test_unauthorised' => 'La clé API est incorrecte, révoquée ou expirée.',
    'zinalog_test_address_refused' => 'La clé API est correcte, mais elle n\'autorise pas l\'adresse IP de ce serveur, :ip. Dans Zinalog, créez une nouvelle clé avec :ip dans « Allowed IPs », ou en laissant ce champ vide.',
    'zinalog_test_address_unknown' => 'La clé API est correcte, mais elle n\'autorise que certaines adresses IP et Zinalog ne peut pas déterminer celle de ce serveur. Définissez TRUST_PROXY=true sur le serveur Zinalog et redémarrez-le, ou créez une nouvelle clé en laissant « Allowed IPs » vide.',
    'zinalog_test_forbidden' => 'Un service placé devant Zinalog, comme Cloudflare ou un pare-feu, a refusé la requête (403) avant que Zinalog ne vérifie la clé API. Autorisez-y les requêtes de ce serveur vers /api/logs.',
    'zinalog_test_rate_limited' => 'Cette clé API a atteint sa limite. Réessayez dans une minute.',
    'zinalog_test_unreachable' => 'Le serveur n\'a pas répondu, ou a renvoyé une erreur. Vérifiez l\'adresse et que Zinalog fonctionne.',
    'zinalog_test_rejected' => 'Cette adresse ne répond pas comme un serveur Zinalog (statut :status). Utilisez l\'adresse de votre tableau de bord, en https:// s\'il a un certificat.',
    'stripe_public_key' => 'Clé Publique Stripe',
    'stripe_secret_key' => 'Clé Secrète Stripe',
    'stripe_webhook_secret' => 'Clé Secrète Webhook Stripe',

    // Informations utilisateur
    'name' => 'Nom',
    'email' => 'Email',
    'phone' => 'Téléphone',
    'phone_login_helper' => 'Facultatif. Les comptes existants peuvent toujours se connecter avec ce numéro.',
    'must_change_password' => 'Pour des raisons de sécurité, choisissez un nouveau mot de passe avant de continuer. Ce compte utilise encore le mot de passe par défaut.',
    'password_must_differ' => 'Le nouveau mot de passe doit être différent du mot de passe actuel.',
    'password' => 'Mot de Passe',
    'confirm_password' => 'Confirmer le Mot de Passe',
    'created_at' => 'Créé le',
    'updated_at' => 'Mis à Jour le',
    'id' => 'ID',
    'roles' => 'Rôles',

    // Actions & Messages
    'save_changes' => 'Enregistrer les Modifications',
    'settings_saved' => 'Paramètres enregistrés avec succès',
    'settings_not_saved' => 'Rien n’a encore été enregistré. Corrigez d’abord ceci :',
    'uploading_logo' => 'Téléchargement du logo...',

    // Titres
    'configuration_group' => 'Configuration',
    'system_group' => 'Paramètres',
    'site_settings_title' => 'Paramètres du Site',

    // Website
    'website_tab' => 'Site web',
    'homepage_section' => 'Page d\'accueil',
    'homepage_page' => 'Page d\'accueil',
    'homepage_page_help' => 'Une page publiée et publique. Les nouveaux sites commencent avec la page Accueil (Home).',
    'homepage_starter' => 'Aucune page d\'accueil',
    'blog_section' => 'Blog',
    'blog_layout' => 'Mise en page du blog',
    'blog_layout_grid' => 'Grille de cartes',
    'blog_layout_list' => 'Liste',
    'blog_posts_per_page' => 'Articles par page',

];
