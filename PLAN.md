# Plan de construction — API DR Choco L’Incompris

Avancement total : **95 %** (P0 à P9 terminées)

| Phase | Contenu | Routes | Poids | État |
|---|---|---|---|---|
| **P0** | Mise en place du projet (socle) | 1 | 8 % | ✅ Terminée |
| **P1** | Catalogue public et référentiels | 11 + 1 | 12 % | ✅ Terminée |
| **P2** | Comptes clients (code SMS) | 11 + 2 | 10 % | ✅ Terminée |
| **P3** | Socle admin, rôles et vendeurs | 10 | 8 % | ✅ Terminée |
| **P4** | Catalogue admin et images Cloudinary | 14 | 12 % | ✅ Terminée |
| **P5** | Réservations et paiement USSD | 8 + 2 crons | 15 % | ✅ Terminée |
| **P6** | Gestion des réservations (admin) | 10 | 10 % | ✅ Terminée |
| **P7** | Notifications push et tableau de bord | 4 + déclencheurs | 8 % | ✅ Terminée |
| **P8** | Réglages, livraison et pages (admin) | 13 | 6 % | ✅ Terminée |
| **P9** | SEO, sécurité, tests de bout en bout | 5 + pages | 6 % | ✅ Terminée |
| **P10** | Mise en ligne sur cPanel | — | 5 % | ⏳ À faire |

---

## P0 — Mise en place ✅

- [x] Projet Symfony 7.4 LTS (profil API, sans Twig/Turbo/Stimulus)
- [x] JWT repris **à l’identique** du backend de référence : même configuration lexik (RS256, 1 h, Bearer), **mêmes clés** (lexik 3.2 : extension PHP `sodium` activée dans XAMPP, sauvegarde `php.ini.bak-avant-sodium`)
- [x] Cloudinary repris **à l’identique** (même compte, même service) — seul le dossier change : `drchoco/products`
- [x] Twilio (SMS) repris : `send()` et normalisation +237
- [x] PawaPay repris mais **désactivé** (`PAWAPAY_ENABLED=0`)
- [x] Sessions **séparées** : client 90 jours glissants (`drc_refresh`, Path=/api) ; admin 12 h maximum (`drc_admin_refresh`, Path=/api/admin/auth, SameSite=Strict)
- [x] Rotation des jetons avec délai de grâce de 30 s et révocation de la famille en cas de réutilisation
- [x] Client bloqué / vendeur désactivé : accès coupé immédiatement
- [x] Erreurs au format du contrat `{code, message, details}` en français (404, 405, 401, 403, 422, 429, 500…)
- [x] Routes publiques : un jeton expiré ou invalide est ignoré (contrat §2.4.5)
- [x] Rôles : owner, manager (super admins), seller (vendeur rattaché à une ville)
- [x] Dates en UTC, tri insensible aux accents (`utf8mb4_unicode_ci`), langue française
- [x] `.htaccess` Apache (cPanel) avec transmission de l’en-tête Authorization
- [x] Base `drchoco_db` : tables `users`, `admins`, `refresh_tokens` (1 migration)
- [x] `GET /api/health`, commandes `app:create-owner` et `app:diagnostic`
- [x] Relecture adverse (3 relecteurs + contre-vérification) : 1 bloquant et 5 majeurs corrigés
  - jetons marqués « drchoco » : un jeton émis par le backend de référence (mêmes clés) est refusé
  - jeton client sur /api/admin (ou l'inverse) : 403 ; 401 admin = `ADMIN_UNAUTHORIZED`
  - le JWT admin ne dépasse jamais la fin de session (12 h)
  - une panne pendant le rafraîchissement ne déconnecte plus le client
  - `symfony/mime` ajouté (contrôle du type des images avant envoi Cloudinary)
  - erreurs métier journalisées en « info » (pas d'alerte de panne)
- [x] 28 tests automatiques au vert (aussi lancés fichier par fichier)

**Vérifier soi-même :** `php bin/console app:diagnostic` puis `php bin/phpunit`.

## P1 — Catalogue public et référentiels ✅

- [x] Tables : `categories`, `sub_categories`, `products`, `product_variants`, `looks`, `delivery_cities`, `agencies`, `content_pages`, `app_settings` (1 migration)
- [x] Chaque article porte sa **ville** (Yaoundé ou Douala) et son **vendeur** (rempli à partir de P4)
- [x] `GET /api/categories` : nombres d'articles calculés en direct
- [x] `GET /api/products` : filtres ville (sans accents ni casse), catégorie, sous-catégorie, tailles répétées, tranches de prix, stock, look, recherche ; tris ; pagination ; facettes calculées sur la ville et la catégorie
- [x] `GET /api/products/{slug}` : fiche complète + 6 articles associés (même sous-catégorie, puis même catégorie, même ville en premier) ; 404 `NOT_FOUND`
- [x] `GET /api/search/suggest` : même recherche que la liste, filtre de ville
- [x] `GET /api/looks`, `GET /api/looks/{id}` : articles retirés ignorés
- [x] `GET /api/settings/public` : boutique de Yaoundé, codes USSD Orange Money et MTN MoMo réels ; ne tombe jamais (valeurs de départ si rien n'est enregistré)
- [x] `GET /api/delivery/cities`, `GET /api/delivery/agencies?city=` (nom sans accents ni casse, ou identifiant)
- [x] `GET /api/pages/{slug}` : 404 `PAGE_NOT_FOUND` avec `details.slug`
- [x] `POST /api/client-errors` : journal dédié de 30 jours, sans donnée personnelle, 20 envois par heure et par adresse IP
- [x] **En plus** : `POST /api/cart/validate` (prévu en P5, avancé car le panier l'appelle dès maintenant)
- [x] Cache : `public, max-age=60, stale-while-revalidate=600` + ETag (304), pages `max-age=300` ; écritures `no-store`
- [x] Articles retirés de la vente ou catégorie masquée : invisibles partout (liste, fiche, looks, compteurs, panier)
- [x] `php bin/console app:seed` : données de départ identiques aux mocks du front (sans danger à relancer)
- [x] Vérifications :
  - 33 tests automatiques du catalogue (63 au total), aussi dans le désordre et fichier par fichier ;
  - réponses réelles validées par les schémas de contrôle du front (24 fiches, 0 écart) ;
  - 32 combinaisons de filtres comparées aux mocks du front : mêmes articles, même ordre, mêmes facettes ;
  - front compilé et ouvert dans un navigateur automatisé : accueil, explorer (Douala), fiche, pages lus sur la vraie API
- [x] Front : interrupteur `VITE_API_REAL_ROUTES` (bascule route par route, le reste reste simulé)

Écarts volontaires avec les mocks : recherche à plusieurs mots (chaque mot doit être présent, le nom passe en tête) ; articles associés de la même ville d'abord ; vendeur jamais exposé au public.

## P2 — Comptes clients (code SMS) ✅

- [x] Tables : `otp_codes`, `addresses`, `favorites` ; `users.last_login_at` (1 migration)
- [x] `POST /api/auth/otp/request` : code à 6 chiffres par SMS (Twilio, service repris à l’identique), jamais stocké en clair (empreinte HMAC), valable 5 min
  - renvoi après 60 s (une nouvelle demande plus tôt ne renvoie pas de SMS) ; un nouveau code annule le précédent ;
  - 3 demandes en 10 min et 10 par jour par numéro ; 30 par heure par adresse IP (réseau /64 en IPv6) ;
  - plafond de SMS par jour pour toute la boutique (`OTP_DAILY_SMS_LIMIT`, 300) : protection des coûts ;
  - SMS court (alphabet de base, 1 seul SMS), ligne `@<domaine> #code` pour le remplissage automatique sur Android (`OTP_WEBOTP_HOST`)
- [x] `POST /api/auth/otp/verify` : compte créé à la première connexion (`isNewUser`) ; 5 codes faux bloquent le numéro 10 min ; 30 codes faux en 10 min par adresse IP ; session ouverte dans la même transaction (une panne ne fait jamais perdre le code)
- [x] `POST /api/auth/refresh` (rotation, 401 `NO_SESSION` seulement si la session est vraiment refusée) et `POST /api/auth/logout` (204 dans tous les cas, cet appareil seulement)
- [x] `GET /api/me`, `PATCH /api/me` (champs envoyés seulement ; ville = ville desservie, une ville inchangée n’est pas recontrôlée)
- [x] Carnet d’adresses : `GET`, `POST`, `PATCH`, `DELETE /api/me/addresses` — mêmes règles que le formulaire du front, une seule adresse par défaut (même avec deux appareils), pas de doublon au double appui, 20 adresses au plus, adresse d’un autre client = « introuvable »
- [x] Favoris : `POST /api/favorites` (fusion à la connexion) ; **en plus** `GET /api/favorites` et `DELETE /api/favorites/{id}` (prévus par le contrat §16)
- [x] Compte bloqué : ni code, ni connexion, ni rafraîchissement
- [x] Protections : envois forcés depuis un autre site refusés sur `/api/auth/*` (origine contrôlée, JSON obligatoire) ; 60 écritures par minute et par client
- [x] Cache : lectures privées en `private, no-cache` (lisibles hors connexion par le service worker, contrat §17 question 1), écritures en `no-store`
- [x] Commandes : `app:purge` (tâche quotidienne : codes de plus de 48 h, sessions expirées, vieux fichiers de verrou), `app:sms:test` (SMS d’essai), `app:diagnostic` (état de l’envoi des codes)
- [x] `OTP_SMS_TRANSPORT=log` : en développement, codes écrits dans `var/log/dev.log` au lieu d’un SMS (ignoré en production)
- [x] Front : relais `/api` facultatif `VITE_DEV_API_PROXY` (même domaine en développement, nécessaire au cookie de session) ; routes P2 ajoutées à `VITE_API_REAL_ROUTES`
- [x] Vérifications :
  - 64 nouveaux tests automatiques (127 au total), aussi dans le désordre et fichier par fichier ;
  - relecture adverse (4 relecteurs + contre-vérification) : 13 problèmes confirmés et corrigés (2 importants, 11 mineurs) ; seconde relecture des corrections : 4 problèmes mineurs de plus, corrigés ;
  - front compilé et ouvert dans un navigateur automatisé sur la vraie API : code faux (« Il vous reste 4 essais »), connexion par code, étape « prénom », rechargement (session retrouvée), adresse, favoris fusionnés, déconnexion, reconnexion — tout au vert, aucun écart de contrat signalé par l’app
- [x] Front (non enregistré dans git) : le cache hors connexion des données personnelles est vidé aussi quand la session est refusée et avant chaque connexion (téléphone partagé)

Écarts volontaires avec les mocks : nouvelle demande de code dans les 60 s = pas de nouveau SMS ; code mal formé (pas 6 chiffres) refusé sans consommer d’essai ; compte bloqué : 403 `ACCOUNT_BLOCKED` ; favoris d’articles retirés ignorés.

## P3 — Socle admin, rôles et vendeurs ✅

- [x] Rôles : **owner** et **manager** (super admins, tout voir), **seller** (vendeur rattaché à Yaoundé ou Douala) ; droits contrôlés par le serveur
- [x] `POST /api/admin/auth/login` (e-mail ou téléphone + mot de passe), `/refresh`, `/logout` : session admin séparée de celle des clients, 12 h au plus, cookie strict
  - 5 mots de passe faux par compte (e-mail et téléphone ensemble) ou 20 par adresse IP en 15 min : blocage ;
  - identifiant inconnu : même réponse et même temps qu’un mot de passe faux ; compte désactivé : refusé (après le bon mot de passe seulement)
- [x] Vendeurs (super admins seulement) : `GET`, `POST /api/admin/sellers`, `PATCH`, `DELETE /api/admin/sellers/{id}`
  - changement de ville : ses articles le suivent ; désactivation ou nouveau mot de passe : accès coupé aussitôt (sessions et jeton en cours) ;
  - suppression refusée tant qu’il a des articles ; mot de passe de 10 caractères, ni « choco2026 » ni mot de passe connu
- [x] `GET /api/admin/dashboard` : alertes de stock réelles (limitées à sa ville pour un vendeur) ; ventes et réservations à zéro jusqu’à la P5
- [x] `GET /api/admin/search` (articles ; réservations à la P5) et `GET /api/admin/customers` (super admins : clients inscrits et leurs adresses ; vendeur : ses clients, à partir de la P5)
- [x] Chaque jeton est lié à son compte (identifiant, type, empreinte du mot de passe) : un jeton ne peut jamais ouvrir un autre compte
- [x] Réponses de l’administration jamais mises en cache ; URL encodées soumises aux mêmes contrôles
- [x] Commandes : `app:create-admin` (gérant ou vendeur), `app:admin:update` (mot de passe, désactivation, tout rôle), `app:diagnostic` (propriétaire actif présent)
- [x] Front (non enregistré dans git) : formulaire vendeur sans mot de passe pré-rempli (10 caractères) ; abonnement aux notifications admin envoyé avec le jeton admin
- [x] Vérifications :
  - 33 nouveaux tests (160 au total), aussi dans le désordre et fichier par fichier ;
  - relecture adverse (4 relecteurs + contre-vérification) : 23 constats confirmés (3 importants), tous corrigés ;
  - navigateur sur la vraie API : super admin, vendeur de Douala (menu limité, écran vendeurs refusé par le serveur), vendeur désactivé — 21/21, aussi après les corrections de la relecture

Les autres écrans d’administration (catalogue, réservations, réglages) arrivent en P4, P6 et P8.

## P4 — Catalogue admin et images Cloudinary ✅

- [x] `GET /api/admin/products` : liste filtrée (catégorie, ville et vendeur pour les super admins, état du stock, recherche sans accents), triée, paginée (24 par page, 50 au plus) ; résumé du stock calculé avant les filtres
- [x] `GET`, `POST /api/admin/products`, `PATCH`, `DELETE /api/admin/products/{id}` (identifiant ou slug), `PATCH /api/admin/products/{id}/stock`
  - vendeur : ses articles et ceux de sa ville sans vendeur ; ce qu’il crée ou modifie lui est rattaché, dans sa ville ;
  - super admin : choisit le vendeur ; un article qui a un vendeur est toujours dans la ville de ce vendeur, la ville choisie ne vaut que sans vendeur ;
  - variantes retrouvées par couleur et taille (taille comparée sans accents, casse ni espaces en trop) : leurs identifiants et leurs stocks restent ; ceux inventés par le front (`var-…`) sont ignorés ;
  - nouvelle adresse (slug) : les looks suivent ; suppression : l’article est retiré de la vente (fiches, recherche, looks), son adresse est libérée, l’historique reste ;
  - messages d’erreur précis, affichés tels quels par le formulaire (photo non envoyée, photo d’exemple, couleur, taille en double…)
- [x] Catégories : `GET`, `POST /api/admin/categories`, `PATCH /api/admin/categories/{id}` (avec la liste complète des sous-catégories) ; une sous-catégorie retirée laisse ses articles dans la catégorie ; une catégorie et une sous-catégorie n’ont jamais le même slug
- [x] Looks : `GET`, `POST /api/admin/looks`, `PATCH`, `DELETE /api/admin/looks/{id}` ; seuls les articles en vente sont gardés (20 au plus)
- [x] Catégories et looks modifiables par toute l’équipe, comme le prévoit l’écran du front
- [x] `POST /api/admin/media` : image (JPEG, PNG ou WebP, 5 Mo au plus, type réel vérifié) envoyée sur Cloudinary (`drchoco/products`, `categories`, `looks`), convertie en WebP, 1 200 px au plus ; erreurs lisibles (trop lourde, envoi interrompu, panne de Cloudinary)
- [x] Cloudinary : la seule ligne fautive héritée (`deleteResourcesByPrefix` → `deleteAssetsByPrefix`) corrigée avec accord ; ajout de l’envoi des images du catalogue, rien d’autre de changé
- [x] Front (non enregistré dans git) : photos envoyées au serveur au lieu d’adresses `blob:` ; nouvel article sans photo d’exemple ; option « Aucune sous-catégorie » ; une photo refusée n’empêche pas d’ajouter les autres ; messages du serveur affichés
- [x] Vérifications :
  - 21 nouveaux tests (181 au total), aussi dans le désordre et fichier par fichier ;
  - relecture adverse : 20 constats confirmés, tous corrigés ;
  - navigateur sur la vraie API (super admin) : liste, création et modification par le vrai formulaire, stock rapide, catégorie, look, écran « Looks & Catégories », suppression — 16/17, le dernier contrôle (article disparu du site) refait directement sur l’API : l’écart venait du cache de 60 s du catalogue public dans le navigateur du test
  - envoi réel vers Cloudinary non exercé (service simulé dans les tests) : à essayer une fois avec une vraie photo

## P5 — Réservations et paiement USSD ✅

- [x] `POST /api/reservations` (en-tête `Idempotency-Key`) : prix, frais et total recalculés par le serveur
  - un panier = une seule ville de boutique (`422 MIXED_CITIES`) ;
  - retrait gratuit à la boutique de la ville des articles (Yaoundé ou Douala) ;
  - livraison à domicile dans la ville de la boutique (prix de la boutique), sinon envoi par une agence choisie par le client, au prix de cette agence ;
  - stock retiré sous verrou (`409 STOCK_CONFLICT` avec les lignes du panier mises à jour) ; la même demande renvoyée donne la même réservation
- [x] `GET /api/reservations?status=reserved`, `?scope=active|done&page=`, `GET /api/reservations/summary`, `GET /api/reservations/{ref}` ; la réservation d’un autre client : 404
- [x] `POST /api/reservations/{ref}/proof` : capture JPEG, PNG ou WebP (10 Mo), rangée hors du site public sans ses métadonnées (GPS), lien signé valable 1 h ; une même capture ne paie pas deux réservations ; 20 envois par heure
- [x] `POST /api/reservations/{ref}/cancel` : réservée, paiement rejeté, en attente de validation ou confirmée ; articles remis en vente
- [x] Expiration à l’échéance sans paiement (à la lecture et par la tâche `app:reservations:expire`, toutes les 5 min) ; « en attente de validation » n’expire jamais ; rappel 2 h avant (`app:reservations:remind`, toutes les 15 min ; écrit dans le journal, notification push en P7)
- [x] Livraison : `GET /api/delivery/cities?from=` et `/api/delivery/agencies?from=` (selon la boutique de départ), prix et boutique de départ par agence ; réglages publics : une boutique par ville (`shops`) ; `/cart/validate` donne la ville de chaque article
- [x] Stock de l’administration : le formulaire et le stock rapide envoient le stock vu à l’ouverture ; seul l’écart est appliqué (une réservation faite pendant ce temps n’est plus effacée)
- [x] Front (non enregistré dans git) : panier de deux villes bloqué avec un message ; formulaire de réservation selon la ville du panier (boutique de retrait, agences et leurs prix) ; envoi de `previousStock` dans l’administration ; contrat mis à jour (`docs/CONTRAT_API.md` §18)
- [x] Vérifications :
  - 24 nouveaux tests (205 au total), aussi dans le désordre et fichier par fichier ;
  - relecture adverse (4 relecteurs + contre-vérification) : 8 constats, 5 confirmés (4 distincts), tous corrigés — dont l’écrasement du stock par l’administration ;
  - navigateur sur la vraie API : panier de deux villes bloqué, connexion par code, retrait à Yaoundé par le vrai formulaire, écran de paiement (45 000 FCFA, code marchand), envoi de la capture, remerciement, suivi, retrait à Douala, annulation et stock remis — 19/19

## P6 — Gestion des réservations (admin) ✅

- [x] `GET /api/admin/reservations` : onglets (à valider, à préparer, prêtes, en livraison, à surveiller, terminées, toutes) avec leurs compteurs, filtres (statut, mode, ville, boutique, opérateur), recherche (référence, nom, téléphone, ville), 20 par page ; preuves à vérifier d’abord, la plus ancienne en premier
- [x] `GET /api/admin/reservations/{ref}` : fiche complète (vendeur de chaque article, membre de l’équipe qui a agi, état de la preuve), contrôle des captures en double, notes internes, agences possibles pour la remise
- [x] Paiement (super admin seulement) : `validate-payment` (preuve acceptée, ou validation manuelle tant que l’échéance n’est pas passée) ; `reject-payment` (motif de 3 à 200 caractères montré au client, **au moins 6 h** pour renvoyer une preuve, échéance d’origine jamais raccourcie, nouveau rappel possible)
- [x] Étapes : `status` (préparation, en route, livrée, retirée) et `package-ready` (1 à 3 photos du colis en `multipart`, privées, sans métadonnées, liens signés 1 h ; prête en boutique ou remise à l’agence / au livreur ; agence modifiable sans changer le prix payé) ; toute autre étape refusée ; double clic sans effet
- [x] `cancel` (super admin) : depuis tout statut non terminé, articles remis en vente, motif montré au client ; `notes` : notes internes jamais montrées au client
- [x] Vendeur : seulement les réservations qui contiennent ses articles (ou des articles sans vendeur de sa ville) ; ailleurs 404 ; paiement et annulation 403 (aussi par `security.yaml`)
- [x] Recherche rapide, clients (nombre de réservations, total payé, historique ; vendeur : ses clients seulement, sans leurs adresses) et compteurs du tableau de bord (à valider, à préparer, prêtes, expirent dans 3 h, en cours, file d’action) calculés sur les réservations
- [x] Côté client : photos du colis, date « colis prêt », vignette dans la liste et le résumé, dernière étape atteinte d’une réservation annulée
- [x] Front (non enregistré dans git) : photos du colis envoyées en vrais fichiers, boutons de paiement et d’annulation réservés au super admin (« Le super admin vérifie ce paiement. » pour un vendeur), messages d’erreur du serveur affichés, notifications de démonstration retirées, boutique réelle (Yaoundé ou Douala) au lieu de « Akwa / Yaoundé » écrits en dur, nouveau délai après un rejet ; contrat mis à jour (`docs/CONTRAT_API_ADMIN.md` §3)
- [x] Vérifications :
  - 20 nouveaux tests (225 au total), aussi dans le désordre et fichier par fichier ;
  - relecture adverse (4 relecteurs + contre-vérification) : 5 constats, 1 confirmé (relevé deux fois) et corrigé — le tableau de bord lisait le stock avant de faire expirer les réservations échues ; 2 renforcements ajoutés (contrôle des doublons réservé au super admin, activité d’un client limitée au périmètre du vendeur) ;
  - navigateur sur la vraie API (écrans réels) : client qui réserve et envoie sa preuve, super admin qui valide, prépare, envoie la photo du colis, confirme le retrait, rejette une autre preuve avec motif, ajoute une note, annule (stock remis) ; vendeur de Douala limité à sa réservation, sans boutons de paiement, 403 côté serveur ; client qui voit la photo, la réservation retirée et le motif du rejet — 31/31, aussi après les corrections

## P7 — Notifications push et tableau de bord ✅

- [x] Abonnement des appareils : `POST /api/push/subscribe` (jeton client, ou cookie de session pour le service worker qui renouvelle l’abonnement), `POST /api/push/unsubscribe`, `POST /api/admin/push/subscribe`, `POST /api/admin/push/unsubscribe` ; seuls les services de push des navigateurs sont acceptés ; un appareil = le dernier compte connecté ; 10 appareils au plus par compte ; route à cookie protégée contre les envois depuis un autre site
- [x] Notifications réelles (chiffrées, signées avec les clés VAPID de la boutique, `minishlink/web-push`) :
  - équipe : nouvelle réservation (super admins et vendeurs concernés), preuve de paiement à vérifier (super admins), annulation par un client qui avait payé (super admins) ;
  - client : paiement validé, paiement rejeté (motif et nouvelle heure limite), colis prêt avec la photo du colis, en route, livré ou retiré, réservation bientôt expirée, annulée par la boutique (remboursement annoncé si elle était payée)
- [x] Envoi sans processus permanent (cPanel) : file d’attente en base, envoi juste après la réponse puis par la tâche `app:push:send` chaque minute ; nouveaux essais (1, 5, 15, 60 min) ; appareil désabonné supprimé ; une notification en retard ne remplace jamais une plus récente ; clés refusées signalées dans le journal ; une panne d’envoi n’annule jamais une action
- [x] Commandes : `app:push:vapid-keys` (clés écrites dans `.env.local`, clé privée jamais affichée), `app:push:send`, `app:push:test` ; `app:purge` nettoie aussi les vieilles notifications et les appareils inactifs sans session ; `app:diagnostic` vérifie les clés et le chiffrement
- [x] Chiffres de ventes réels du tableau de bord (aujourd’hui, 7 jours, 30 jours, année, en heure du Cameroun) et de la liste des vendeurs : chiffre d’affaires des paiements validés (hors frais de livraison, annulées exclues), pièces, réservations créées et confirmées, taux de transformation, panier moyen, opérateurs, modes de réception, articles les plus vendus ; un vendeur ne voit que ses ventes
- [x] Front (non enregistré dans git) : deux nouveaux types de notification (preuve à vérifier, réservation annulée), bouton « Activer les notifications » dans l’administration, désabonnement de l’appareil à la déconnexion admin, notifications reçues aussi dans l’administration (message et rafraîchissement), notifications possibles en bascule progressive ; contrats mis à jour (`docs/CONTRAT_API.md` §2.11, `docs/CONTRAT_API_ADMIN.md` §6)
- [x] Vérifications :
  - 24 nouveaux tests (249 au total), aussi dans le désordre ; le vrai chiffrement est testé (message déchiffré avec la clé de l’appareil) ;
  - relecture adverse (4 relecteurs + contre-vérification) : 9 constats, 6 confirmés, tous corrigés — dont la purge qui pouvait retirer l’appareil d’un client encore connecté ;
  - navigateur sur la vraie API, avec un faux service de push local : notifications de l’équipe et du client reçues, déchiffrées et contrôlées (textes, photo du colis, signature VAPID, en-têtes), remises au vrai service worker et affichées dans l’administration et dans l’application, chiffre d’affaires du jour affiché — 21/21, aussi après les corrections

## P8 — Réglages, livraison et pages (admin) ✅

- [x] Réglages (`GET`/`PATCH /api/admin/settings`) : modification partielle vérifiée en entier avant d’enregistrer ; opérateurs Mobile Money (nom, code marchand, code USSD composable, QR code, étapes, actif ; au moins un actif), délai de paiement, taille maximale d’une capture (limitée à ce que le serveur accepte), paiement des frais de livraison, WhatsApp, une boutique par ville (nom, adresse, horaires, lien Maps, prix de la livraison à domicile) ; ancienne boutique principale tenue à jour ; enregistrements simultanés sans écrasement ; changements de codes marchands signalés dans le journal
- [x] Villes de livraison (`/api/admin/delivery/cities`) : ajout, modification, suppression ; Yaoundé et Douala protégées (ni renommées, ni masquées, ni supprimées) ; ville avec agences non supprimée (409, message clair) ; ville renommée aussi dans les adresses et profils des clients
- [x] Agences (`/api/admin/delivery/agencies`) : ajout, modification, suppression ; prix propre ou prix de la ville, boutique de départ, proposée ou masquée ; téléphone mis en forme
- [x] Pages (`/api/admin/pages`) : les 9 pages en Markdown, publiées à l’enregistrement, passages « [À COMPLÉTER …] » comptés, espaces insécables du français (même règle que le front)
- [x] Réservé au super admin (règle d’accès et contrôle dans chaque route) ; vendeur : 403
- [x] Corrections trouvées en relecture : un opérateur désactivé après paiement n’empêche plus l’envoi de la preuve ; carnet d’adresses : livraison à domicile acceptée à Douala ; FAQ et page « Livraison et retrait » à jour pour les deux boutiques
- [x] Front (non enregistré dans git) : écran des réglages (boutiques de Yaoundé et de Douala, prix de la livraison à domicile), villes et agences (prix, boutique de départ, proposée), pages, messages d’erreur ; réglages publics toujours relus sur le réseau par le service worker (codes de paiement jamais périmés) ; contrat mis à jour (`docs/CONTRAT_API_ADMIN.md` §5)
- [x] Vérifications :
  - 10 nouveaux tests (259 au total), aussi dans le désordre ;
  - relecture adverse : 9 constats (aucun grave), tous corrigés, et un défaut plus ancien du carnet d’adresses ;
  - navigateur sur la vraie API (écrans réels) : boutique de Douala et prix de la livraison à domicile, code marchand, ville et agence ajoutées puis visibles ou cachées pour les clients, page modifiée et publiée, vendeur refusé — 22/22, aussi après les corrections

## P9 — SEO, sécurité, tests de bout en bout ✅

**Référencement et partage** (domaine `drchoco.com`)

- [x] Fiche produit servie avec ses balises (titre, prix, photo, description, données structurées) : aperçu correct dans WhatsApp, Facebook et Google ; 404 pour un article inconnu ou retiré
- [x] Plans du site calculés (`/sitemap-index.xml`, catégories, articles), `robots.txt`, image de partage par défaut
- [x] `.htaccess` : `_api` jamais accessible directement, projet refusé s’il est copié dans le site

**Contrôle de sécurité complet** (8 relecteurs, 130 constats lus ; corrigés ou décidés)

- [x] Connexion des clients : SMS comptés seulement quand ils partent, code impossible à deviner pendant l’envoi, un tiers du plafond réservé aux clients connus, aucune adresse IP ni navigateur gardés avec les sessions
- [x] Connexion de l’équipe : compteurs par adresse, par compte et par appareil connu ; mots de passe plus stricts ; changement de mot de passe ; sessions et notifications coupées ensemble
- [x] Réservations : plafonds par client, montant confirmé vérifié, popularité rendue en cas d’annulation, alerte et marque « remboursement à prévoir »
- [x] Paiement : décision prise sur la capture réellement affichée, transaction déclarée deux fois signalée, capture réservée aux super admins, nouveau code marchand = ancien QR code retiré, codes toujours relus
- [x] Images : dimensions limitées, métadonnées cachées retirées partout, disque plein géré, effacement après 12 mois
- [x] Journal d’audit de 400 jours ; client bloqué, déconnecté, exporté ou effacé (`app:customer`)
- [x] Garde-fous de production : secret obligatoire, mode développement fermé au public, `app:diagnostic --production`, `app:seed` sans articles fictifs, clés VAPID écrites d’un coup
- [x] JWT et Cloudinary **inchangés**
- [x] Front (non enregistré dans git) : données d’un client effacées à la déconnexion ou au changement de compte, déconnexion terminée même hors connexion, paiement jamais proposé pour une réservation annulée, codes de paiement récents, écrans de l’administration (mot de passe, clients, remboursements, preuves), politique de sécurité du contenu (CSP) appliquée

**Vérifications**

- [x] Serveur : 359 tests automatiques, aussi dans le désordre ; front : 591 tests
- [x] Relectures adverses : serveur, puis front (19 constats, 15 réels), puis dernières corrections (7 constats, dont 4 déjà corrigés entre-temps) ; tout est corrigé, sauf un point mineur gardé volontairement (brouillon du formulaire effacé quand la session est refusée : téléphone partagé)
- [x] Parcours complet dans Chrome, téléphone et ordinateur, sur la vraie API (front construit pour la mise en ligne, HTTPS, CSP appliquée) : 18 étapes, 123/123 — client, propriétaire, gérant et vendeur ; réservation, paiement, preuve, rejet, colis, retrait, livraison, expiration, annulation, remboursement, client bloqué, téléphone partagé, hors connexion, stock, notifications déchiffrées
- [x] Affichage : 300 contrôles (toutes les pages, de 320 à 1 366 px), aucun débordement — 6 débordements trouvés et corrigés
- [x] Mode production (`APP_ENV=prod`) : 53/53 — en-têtes, adresses fermées, plans du site, erreurs sans détail technique, redirections HTTPS et www
- [x] Données de test supprimées (base et fichiers) ; base de développement mise à jour
- [ ] iPhone (Safari) : à vérifier sur de vrais appareils à la mise en ligne, ce navigateur n’existe pas sur le poste de développement

Reste avant l’ouverture : la mise en ligne elle-même (P10).

## Après P9 — Connexion par WhatsApp (2026-11-27) ✅

- [x] Première version (f81197d) : le client envoyait un code `DRC-XXXXXX` et l'app se connectait toute seule ; remplacée le même jour à la demande du client
- [x] Version retenue (option A) : référence dans le message WhatsApp prérempli, code à 6 chiffres renvoyé sur WhatsApp **seulement au WhatsApp du numéro saisi**, saisi dans l'écran habituel du code ; SMS en secours (`WHATSAPP_OTP.md`)
- [x] Table `whatsapp_login_requests` refaite (numéro, référence, code envoyé, mauvais expéditeur), `otp_codes.channel` (`sms` ou `whatsapp` : seuls les SMS comptent dans le plafond quotidien), `POST /api/auth/whatsapp/start`, `GET`/`POST /api/webhooks/whatsapp` (signature de Meta vérifiée, messages en double ignorés), `whatsappLogin` dans `GET /api/settings/public`
- [x] Front : « Recevoir mon code sur WhatsApp » (simple lien, un appui), écran du code tout de suite, message collé en entier accepté, « Rouvrir WhatsApp », reprise si le téléphone a fermé l'app, « Pas reçu ? Recevoir un code par SMS »
- [x] Essai complet dans Chromium sur la vraie API (faux serveur Meta local) : 32/32
- [ ] À faire à la mise en ligne : 3 secrets dans `.env.local` (dont `WHATSAPP_TOKEN`, obligatoire), migration, adresse de rappel dans la console Meta, publication de l'app Meta

## Après P9 — Application Gestion (2026-12-21) ✅

Demande du client : une application de gestion de la boutique, installable, à `drchoco.com/gestion`. Construite en 4 phases, enchaînées.

- [x] **G1 — Caisse** (b2b674f) : rôle caissière (Yaoundé par défaut, session jusqu’à 4 h du matin), ventes à plusieurs articles tapés à la main, sans connexion avec envoi automatique (jamais deux fois), annulation avec motif, « Vérifier un code », comptes des caissières
- [x] **G2 — Fournisseurs et boutiques partenaires** (a38b8f0) : fiches, marchandises et échéances, versements, reste à payer ou à recevoir, avances, annulations, historique de toutes les actions
- [x] **G3 — Tableau de bord, rapports, historique** (af787cd) : jour, semaine, mois, trimestre et année du calendrier, par ville et par caissière, articles les plus vendus, comparaison avec la période précédente
- [x] **G4 — Rappel des échéances** (ee691e5) : notification chaque matin à partir de 7 h au gérant et au propriétaire ; rappel aux fournisseurs et partenaires prêt à brancher (e-mail, SMS ou WhatsApp), rien n’est envoyé pour l’instant
- [x] 21 routes `/api/gestion/…`, 3 migrations, 1 tâche planifiée (`app:gestion:echeances`, toutes les heures) ; serveur : 449 tests ; front : 823 tests ; essais de bout en bout sur la vraie API : G2 20/20, G3 24/24, G4 29/29
- [x] **Partage des rôles** (21/12/2026, à la demande du client) : une seule administration. La caissière enregistre tout dans l’application Gestion ; le gérant et le propriétaire consultent dans l’administration (« Gestion de la boutique » : vue d’ensemble, ventes, rapports boutique / site / total, fournisseurs, partenaires, historique) et y créent les caissières (« Caissières »). Annulation d’une vente : motif facultatif dans les 15 minutes, obligatoire ensuite. Rappel des échéances à la caissière et à l’administration. Aucune migration ; serveur : 451 tests ; front : 828 tests ; essai de bout en bout sur la vraie API : 34/34
- [x] **Caissière du jour, téléphone du client, numéro de vente** (31/12/2026, à la demande du client) : la caisse demande chaque matin qui la tient et note ce nom sur chaque vente (« Changer » pour la relève) ; téléphone du client facultatif (« Client inscrit : Junior M. ») ; numéro de vente V-000123. « Vérifier » sur toute la plateforme : téléphone (compte, commandes en ligne, achats en boutique), numéro de commande RES-…, numéro de vente V-…, transaction. 1 migration (3 colonnes ajoutées à `gestion_sales`, anciennes ventes numérotées dans l’ordre) ; serveur : 452 tests ; front : 840 tests ; essai de bout en bout sur la vraie API : 26/26
- [x] **Espace fournisseurs et partenaires** (01/01/2027, à la demande du client) : `drchoco.com/espace-pro`, connexion par téléphone et code comme un client ; accès donné par la caissière (« Donner un accès », lien à envoyer sur WhatsApp), vu par l’administration. Le fournisseur confirme marchandises et versements (« J’ai reçu » → reçu R-000001 ; « Je n’ai pas reçu » → alerte à la caissière, au gérant et au propriétaire) ; photo de la preuve sur un versement ; la boutique partenaire envoie son versement avec la preuve, vérifié par la caissière. Rappel après 3 jours sans réponse. 1 migration (ajouts seulement) ; serveur : 457 tests ; front : 851 tests ; essai de bout en bout sur la vraie API : 45/45
- [x] **Publication simplifiée d’un produit** (01/01/2027, à la demande du client) : l’administration publie un produit avec le nom, la catégorie et le prix, puis une carte par couleur (ses photos, ses tailles et quantités) ; description, matière, entretien et guide des tailles repliés et facultatifs ; pastilles de la vraie teinte sur le site. Serveur : adresse (slug) facultative à la création, tirée du nom et rendue unique (« -2 »). Aucune migration ; serveur : 458 tests ; front : 862 tests ; essai de bout en bout sur la vraie API : 28/28
- [x] **Photo choisie = couleur choisie** (01/01/2027, à la demande du client) : sur la fiche produit, balayer ou toucher une photo choisit sa couleur (pastille, adresse `?couleur=`), et c’est cette photo qui part dans le panier puis dans la commande (`items[].image`, vérifiée par le serveur : photo de cet article dans cette couleur, sinon 1re photo de la couleur). Nom de la couleur écrit sur la photo ; lien partagé ouvert sur la photo de sa couleur. Aucune migration ; serveur : 459 tests ; front : 866 tests ; essai de bout en bout sur la vraie API : 23/23
- [ ] À faire à la mise en ligne : fichiers et migrations, tâche planifiée, première caissière (depuis l’administration) ; essai sur un vrai iPhone ou iPad (installation, notifications)
- [ ] Plus tard, si le client le demande : lien avec le catalogue en ligne et son stock, envoi des rappels par WhatsApp ou SMS, ventes par fournisseur (articles reliés au catalogue), clôture de caisse, export

## Décisions prises

| Date | Question | Décision |
|---|---|---|
| 2026-11-16 | Panier limité à une seule ville ? | Oui : un panier (et une réservation) ne contient que des articles d’une seule ville |
| 2026-11-16 | Retrait en boutique possible à Douala ? | Oui : retrait en boutique à Yaoundé et à Douala (une boutique par ville) |
| 2026-11-16 | Qui valide les paiements Mobile Money ? | Le super admin (propriétaire ou gérant), à partir des preuves envoyées par le client |
| 2026-11-16 | Délai après un paiement rejeté ? | 6 h de plus pour renvoyer une preuve, sans jamais raccourcir le délai d’origine |
| 2026-11-17 | Que voit et fait un vendeur sur les réservations ? (choix par défaut, P6) | Les réservations qui contiennent ses articles (ou des articles sans vendeur de sa ville) : préparation, photos, remise, notes ; pas de paiement ni d’annulation |
| 2026-11-17 | Annulation par la boutique ? (choix par défaut, P6) | Super admin seulement ; articles remis en vente tout de suite (comme le dit l’écran) ; remboursement d’un paiement validé fait par Mobile Money hors de l’application |
| 2026-11-17 | Durée de conservation des captures de paiement (et photos du colis) | 12 mois, effacement automatique par `app:purge` (P9) ; l’empreinte d’une capture reste, contre une réutilisation |
| 2026-11-17 | Boutique de Yaoundé | Mokolo, Dubai Market, Yaoundé ; téléphone +237 678 79 47 17 (aussi pris comme numéro WhatsApp de la boutique) |
| 2026-11-17 | Notifications push (choix par défaut, P7) | Le client reçoit la référence seulement (jamais son téléphone) ; l’équipe reçoit le nom et le montant ; pas de notification pour la préparation ni l’expiration ; ventes datées par la validation du paiement, « aujourd’hui » depuis minuit à l’heure du Cameroun |
| 2026-11-17 | Agences d’expédition (données de départ) | Agences réelles relevées par le propriétaire, au prix publié d’un colis de 0 à 5 kg : Travel Lines Cameroun (1 000 FCFA, Yaoundé ↔ Douala), United Express (à partir de 1 000 FCFA, Yaoundé ↔ Douala), Touristique Express (à partir de 3 000 FCFA, Yaoundé, Douala, Bafoussam). Enregistrées mais cachées tant que leur prix n’est pas connu (devis) : MTA Express, JFI Express, GT Transport (G2T SARL) dans les trois villes. Les 31 agences fictives des maquettes sont retirées. À la réservation, seules les villes où le colis peut arriver sont proposées (aujourd’hui Yaoundé, Douala, Bafoussam) |
| 2026-11-21 | Réglages dans l’administration (choix par défaut, P8) | Super admin seulement ; Yaoundé et Douala ni renommées, ni masquées, ni supprimées ; un opérateur désactivé n’est plus proposé, mais une preuve déjà payée par lui reste acceptée ; textes affichés avec les espaces insécables du français |

| 2026-11-24 | Nom de domaine | `drchoco.com` |
| 2026-11-24 | Limites par client (choix par défaut, P9) | 10 pièces par article, 30 par réservation, 5 réservations ouvertes et 60 pièces en tout, 10 réservations par heure et 30 par jour |
| 2026-11-24 | Captures de paiement vues par les vendeurs ? (choix par défaut, P9) | Non : capture, numéro payeur et transaction pour les super admins seulement |
| 2026-11-24 | Photos du catalogue (choix par défaut, P9) | Seulement les photos importées (Cloudinary) ou du site ; 30 catégories au plus |
| 2026-11-24 | Nouveau code marchand ou USSD (choix par défaut, P9) | L’ancien QR code est retiré tant qu’une nouvelle image n’est pas fournie |
| 2026-11-24 | Taille ou couleur ajoutée par un collègue pendant une modification (choix par défaut, P9) | Son stock est gardé (il n’est plus remis à 0) |
| 2026-12-10 | QR code de paiement dessiné par l’application, avec le montant | L’image des réglages ne sert plus qu’à un opérateur sans code USSD ; étape « Depuis un autre téléphone » mise à jour par migration |
| 2026-12-10 | 6 derniers caractères du numéro de transaction, facultatifs | Doublon signalé en comparant la fin ; deux numéros entiers sont toujours comparés en entier |
| 2026-12-10 | 1 MALOW = 1 FCFA (2 FCFA avant) ; 1 000 MALOWS offerts à l’inscription = 1 000 FCFA | Soldes existants laissés tels quels (comptes d’essai seulement, décision du propriétaire) ; nombre de MALOWS des autres bonus inchangé ; migration de textes seulement |
| 2026-12-21 | Qui enregistre dans la Gestion ? | La caissière seulement (ventes, fournisseurs, partenaires, versements) ; le gérant et le propriétaire consultent dans l’administration, où ils créent les caissières. Une seule administration ; fiches partagées entre les villes tant qu’il n’y a qu’une caissière à Yaoundé |

## Points ouverts (à décider)

| Avant | Question | Proposition |
|---|---|---|
| P10 | Compte Twilio **d’essai** (expéditeur +1) : SMS seulement vers des numéros vérifiés | En attente des clés du compte payant : il suffira de remplacer `TWILIO_*` dans `.env.local` (aucun code à changer). D’ici là : numéros vérifiés dans la console Twilio, ou `OTP_SMS_TRANSPORT=log` en développement |
| P10 | Domaine de l’app pour le remplissage automatique du code sur Android | `OTP_WEBOTP_HOST=drchoco.com` dans `.env.local` |
| Quand vous voulez | Code de retrait en boutique : la référence (RES-000124) est facile à deviner | Aujourd’hui : pièce d’identité demandée au comptoir (rappel à l’écran). Mieux : un code de 4 à 6 chiffres par réservation, montré au client quand le colis est prêt |
| Quand vous voulez | Numéro de téléphone réattribué par l’opérateur : le nouveau propriétaire ouvre l’ancien compte | Archiver un compte sans activité depuis 12 mois quand son numéro se reconnecte |
| Quand vous voulez | Réponse perdue au moment où la session est renouvelée (réseau coupé) : le client doit parfois se reconnecter | Tolérer un second renouvellement ; assouplit un peu la protection contre le vol de session |
| P10 | Dépôts GitHub | Les passer en privé (l’historique contient un ancien secret de développement, refusé en production) |
| P10 | Textes « [À COMPLÉTER] » des pages légales et de la FAQ | À saisir dans l’administration (Pages) avant la mise en ligne ; le nombre restant y est affiché |
| P10 | Boutique de Douala : adresse exacte, horaires, lien Maps (aujourd'hui « adresse exacte à confirmer ») ; horaires de la boutique de Yaoundé (aujourd’hui « Lun – Sam · 9 h 30 à 19 h 30 », supposés) ; prix de la livraison à domicile dans chaque ville (1 500 FCFA supposé à Yaoundé et à Douala) ; adresses et horaires des agences (« à confirmer par téléphone ») ; prix réels d’United Express et de Touristique Express (prix « à partir de ») ; prix de MTA Express, JFI Express et GT Transport pour les activer ; agences dans les autres villes (Bamenda, Buea, Kribi…), qui ne sont pas proposées tant qu’elles n’en ont pas | À saisir dans l’administration (Réglages, Livraison) avant la mise en ligne, ou à me transmettre |
| P10 | Captures de paiement et photos du colis gardées dans `var/private/proofs` et `var/private/packages` (hors du site public) : à inclure dans les sauvegardes | Sauvegarde avec la base ; conservation de 12 mois (effacement automatique fait en P9) |
| P10 | Domaine `drchoco.com` | Pas encore enregistré le 24/11/2026 (aucune réponse DNS) : à réserver |
| P10 | Compte propriétaire | Aucun dans la base de développement (seulement un vendeur) : `php bin/console app:create-owner` |
| P10 | Offre cPanel (PHP 8.3 ou plus, base, SSH, crons) | À choisir |
| P10 | Notifications push en production | Créer les clés une fois sur le serveur (`app:push:vapid-keys --write=.env.local`), construire le front avec la clé publique (`VITE_VAPID_PUBLIC_KEY`), tâche `app:push:send` chaque minute ; vérifier que l’hébergeur autorise une tâche par minute |
| P10 | Montage sur cPanel : les routes gardent le préfixe `/api` | Projet hors de `public_html`, son dossier `public/` exposé sous `public_html/_api` (lien), et règle du `.htaccess` du front : `^api(/.*)?$ → _api/index.php` |
