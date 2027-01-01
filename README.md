# drchoco_backend

API Symfony 7.4 de l’application **DR Choco L’Incompris** (PWA e-commerce : réservation, paiement Mobile Money par code USSD, suivi, administration multi-vendeurs Yaoundé / Douala).

- Front : projet `dr_choco` (React). Contrat d’API : `docs/CONTRAT_API.md` et `docs/CONTRAT_API_ADMIN.md` du front.
- Avancement et phases : voir [PLAN.md](PLAN.md).

## Prérequis

- PHP 8.2 ou plus, avec les extensions `pdo_mysql`, `openssl`, `sodium`, `curl`, `mbstring`, `fileinfo`
- MariaDB 10.4+ / MySQL 8, Composer 2

## Installation locale

```bash
composer install
# Créer .env.local (jamais versionné) avec : APP_SECRET (php -r "echo bin2hex(random_bytes(32));"), DATABASE_URL,
# JWT_PASSPHRASE, CLOUDINARY_URL, TWILIO_*, ADMIN_PHONE_NUMBER, PAWAPAY_* (PAWAPAY_ENABLED=0) — voir la liste dans .env
# Copier les clés JWT dans config/jwt/private.pem et config/jwt/public.pem (jamais versionnées)
php bin/console doctrine:migrations:migrate
php bin/console app:seed                # données de départ : catalogue, looks, villes, agences, pages, réglages
php bin/console app:create-owner        # compte propriétaire (mot de passe demandé, masqué)
php bin/console app:create-admin        # gérant ou vendeur (Yaoundé / Douala)
php bin/console app:diagnostic          # vérifie base, JWT, Cloudinary, Twilio, codes SMS, PawaPay
symfony serve                           # ou : php -S 127.0.0.1:8000 -t public
```

L’API répond sous `http://127.0.0.1:8000/api` (ex. `GET /api/health`). En développement (`APP_ENV=dev`), elle ne répond qu’à cet ordinateur et au réseau local ; pour un nom particulier (tunnel d’essai), `APP_DEV_HOSTS=nom1,nom2`. **Mise en ligne : voir « Production » plus bas.**

## Données de départ (`app:seed`)

Les fichiers `data/seed/*.json` reprennent les données de démonstration du front (24 articles répartis entre Yaoundé et Douala, 3 catégories, 4 looks, 15 villes, 9 pages, réglages de paiement USSD), sauf deux fichiers qui contiennent maintenant des **données réelles** : `agencies.json` (agences d’expédition et leurs prix publiés ; `"isActive": false` = agence enregistrée mais cachée aux clients tant que son prix n’est pas connu) et `settings.json` (boutique de Yaoundé, numéro de la boutique). Ne pas les régénérer depuis les mocks du front.

- À la réservation (`/api/delivery/cities?from=`), seules les villes où le colis peut arriver sont proposées : celle de la boutique (livraison à domicile) et celles qui ont au moins une agence active au départ de cette boutique. Sans `from` (profil, adresses), toutes les villes.

- `php bin/console app:seed` : ajoute ce qui manque, sans rien écraser ni supprimer (sans danger à relancer).
- `--only=pages,settings` : seulement certaines parties (`categories`, `products`, `looks`, `delivery`, `pages`, `settings`).
- `--update` : reprend les valeurs du fichier pour ce qui existe déjà (confirmation demandée).
- **En production** : `app:seed` pose une question et ne charge que `categories`, `delivery`, `pages` et `settings`. Les articles et les looks du fichier sont fictifs : ne jamais les charger en ligne (il faudrait les demander avec `--only`).
- Pour régénérer les autres fichiers depuis les mocks du front : voir `tools/export-front-fixtures.ts` (sans `agencies.json` ni `settings.json`).

## Connexion des clients par code SMS (P2)

Le client se connecte avec son numéro : un code à 6 chiffres part par SMS (Twilio), valable 5 min.

| Réglage (`.env.local`) | Rôle |
|---|---|
| `OTP_SMS_TRANSPORT=twilio` | Envoi réel par Twilio (par défaut). |
| `OTP_SMS_TRANSPORT=log` | Développement seulement : aucun SMS, le code est écrit dans `var/log/dev.log` (ignoré en production). |
| `OTP_WEBOTP_HOST=drchoco.com` | Domaine de l’app : le SMS se termine par `@drchoco.com #123456` (remplissage automatique sur Android). |
| `OTP_DAILY_SMS_LIMIT=300` | Plafond de SMS sur 24 h pour toute la boutique (protection des coûts). Un tiers est réservé aux numéros qui ont déjà un compte. |

- **Compte Twilio d’essai** (actuel) : les SMS ne partent que vers les numéros vérifiés dans la console Twilio (*Phone Numbers > Verified Caller IDs*), précédés de « Sent from your Twilio trial account ». Pour tester avec un autre numéro, utiliser `OTP_SMS_TRANSPORT=log`. Avec le compte payant, il suffit de remplacer `TWILIO_*` dans `.env.local`.
- `php bin/console app:sms:test 690000001` : envoie un SMS d’essai (confirmation demandée).
- SMS non parti : le client voit « Impossible d’envoyer le SMS pour le moment » ; `var/log/prod.log` contient « Code de connexion non envoyé… » (numéro masqué) et la raison exacte donnée par Twilio est dans le journal PHP (`error_log` de l’hébergement, jamais servi au public).
- Limites : renvoi après 60 s, 3 demandes en 10 min et 10 par jour par numéro, 30 SMS par heure par adresse IP (une demande sans SMS ne compte pas) ; 5 codes faux bloquent le numéro 10 min.
- Session du client : cookie httpOnly `drc_refresh` (90 jours glissants). Il n’est posé que si l’app et l’API sont sur le **même domaine**.

## Connexion des clients par WhatsApp (après P9, par défaut)

Le code à 6 chiffres arrive **sur WhatsApp** au lieu du SMS : le client appuie sur « Recevoir mon code sur WhatsApp », WhatsApp s'ouvre avec un message déjà écrit qui contient une **référence** (« Je veux recevoir mon code de connexion DR Choco. Réf. K7F2QX ») ; il l'envoie, la boutique répond avec le code, qu'il saisit dans l'app comme un code SMS (`POST /api/auth/otp/verify`). Gratuit : c'est le client qui écrit en premier. **Le code n'est envoyé que si le message vient du WhatsApp du numéro saisi** : la référence seule ne prouve pas que l'on possède le numéro. Le SMS reste en secours. Détails : `WHATSAPP_OTP.md`.

| Réglage | Où | Rôle |
|---|---|---|
| `WHATSAPP_BUSINESS_NUMBER`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_BUSINESS_ACCOUNT_ID`, `WHATSAPP_GRAPH_VERSION`, `WHATSAPP_GRAPH_URL` | `.env` (déjà remplis) | Numéro +237 6 59 88 16 83, identifiants publics de l'app Meta « Dr Choco OTP », adresse de l'API de Meta |
| `WHATSAPP_APP_SECRET` | `.env.local` | Clé secrète de l'app Meta : authentifie chaque message transmis |
| `WHATSAPP_VERIFY_TOKEN` | `.env.local` | Chaîne inventée, recopiée dans la console Meta (adresse de rappel) |
| `WHATSAPP_TOKEN` | `.env.local` | Jeton permanent de l'utilisateur système : **envoie le code au client** |

Sans `WHATSAPP_APP_SECRET` ou `WHATSAPP_TOKEN`, `GET /api/settings/public` répond `whatsappLogin: null` et l'app ne propose que le SMS.

- Routes : `POST /api/auth/whatsapp/start` (app : numéro et référence), `GET` et `POST /api/webhooks/whatsapp` (Meta). Adresse de rappel à donner à Meta : `https://<api>/api/webhooks/whatsapp`, champ `messages`.
- Une demande vaut 10 min et ne donne qu'un code (valable 5 min, mêmes limites que le SMS pour le numéro, hors plafond quotidien de SMS). Message venu d'un autre WhatsApp : une explication, aucun code. Même message transmis deux fois par Meta : traité une fois. Réponses (code, explication) envoyées pendant le traitement de l'envoi de Meta, avant sa réponse 200 (comme le bot RUI : sur cPanel, le travail fait après la réponse peut être coupé) ; une même explication une fois par heure au plus.
- Limites des demandes : 5 en 10 min et 20 par jour par numéro, 30 en 10 min par adresse IP.
- `php bin/console app:diagnostic` lit le numéro chez Meta avec le jeton et vérifie que l'app est abonnée aux messages reçus (aucun message envoyé) ; `php bin/console app:whatsapp:abonner` fait cet abonnement s'il manque.
- Journal : `var/log/whatsapp-AAAA-MM-JJ.log` (chaque étape, 30 jours, heure du Cameroun, jamais le code) ; `php bin/console app:whatsapp:journal` affiche les dernières lignes ; `php bin/console app:whatsapp:essai 6XXXXXXXX` envoie un message d'essai depuis le numéro de la boutique (écrire d'abord au numéro). Dépannage : `WHATSAPP_OTP.md` §10.
- Essai sur le poste de développement : un tunnel HTTPS (`ngrok http 8000`), son nom dans `APP_DEV_HOSTS` (le mode développement est fermé aux autres adresses), son adresse dans la console Meta.

### Tâche planifiée (cPanel)

Chaque heure : `php bin/console app:purge` (codes SMS et demandes WhatsApp de plus de 48 h, sessions finies, fichiers de verrou de `var/lock` inutilisés depuis 2 h, vieilles notifications, captures et photos de plus de 12 mois).

## Portefeuille de pièces (27/11/2026)

- **100 pièces** offertes à la création du compte (première connexion d'un numéro, SMS ou WhatsApp) : `welcomeCoins` dans la réponse de `POST /api/auth/otp/verify`. Les comptes créés avant ne reçoivent rien.
- **1 pièce = 20 FCFA** de réduction sur le prix des articles d'une réservation (`useCoins: true`), jamais sur la livraison ; la réduction est retirée de `total` (montant à payer, code USSD). Rien à payer : la réservation est confirmée tout de suite.
- Pièces **rendues** si la réservation expire ou est annulée (une seule fois, avec la remise en stock).
- Solde : `users.coins` ; historique : table `coin_movements` (bienvenue, dépense, remboursement). Code : `src/Wallet/CoinWallet.php`. Migration `Version20261127200000`.

## MALOWS : portefeuille, parrainage et partage (29/11/2026)

- Les pièces deviennent des MALOWS : **1 MALOW = 2 FCFA** (au lieu de 1 pièce = 20 FCFA). La migration `Version20261129100000` multiplie par 10 les soldes, les mouvements et les pièces utilisées : chaque client garde la même valeur en FCFA. Nom technique `coins` conservé dans l'API.
- Règles (`App\Wallet\MalowRules`, réglages publics `coins`, modifiables par le super admin via `PATCH /api/admin/settings { coins }`) : 1 000 à l'inscription, 2 % du prix des articles payé quand la réservation est retirée ou livrée, parrainage 50 à l'inscription du filleul puis 250 à son premier achat terminé, partage du lien 50 au plus une fois tous les 7 jours.
- `GET /api/me/wallet` (solde, gains, dépenses, code de parrainage, filleuls, prochain bonus de partage, règles, 50 derniers mouvements) et `POST /api/me/wallet/share`. Code de parrainage (`users.referral_code`, 6 caractères) créé à la première ouverture du portefeuille ; `POST /api/auth/otp/verify` accepte `referralCode` (pris en compte à la création du compte seulement, `users.referred_by_id`).
- Chaque gain n'est versé qu'une fois (`coin_movements.reward_key`, unique) ; le solde crédité est relu sous verrou.
- **Depuis le 10/12/2026 : 1 MALOW = 1 FCFA** (`MalowRules::VALUE_FCFA`). Les 1 000 MALOWS de bienvenue valent donc 1 000 FCFA ; les autres bonus gardent leur nombre de MALOWS ; 2 % de 45 000 FCFA = 900 MALOWS. Les soldes existants ne sont pas convertis : il n'y avait que des comptes d'essai. La migration `Version20261210180000` ne corrige que le texte des pages publiées.

## « J'ai bien reçu mon colis » (28/11/2026)

- `POST /api/reservations/{ref}/received` (client) : colis prêt, remis à l'agence, en route ou déjà remis → date notée (`customer_received_at`, migration `Version20261128100000`). **Le statut ne change pas** : la boutique confirme toujours le retrait ou la livraison. Sans effet la seconde fois ; avant la remise : `422 RECEIPT_NOT_ALLOWED`.
- Fiche client : `canConfirmReceipt` (bouton) puis `customerReceivedAt` ; équipe : `customerReceivedAt` dans les lignes et la fiche, notification `package_received` aux super admins et au vendeur concerné tant que la réservation n'est pas clôturée.

## Comptes de l’équipe, administrateurs et livreurs (01/12/2026)

- **Vendeurs** : `PATCH /api/admin/sellers/{id}` (nom, e-mail, téléphone, ville, mot de passe, actif) ; `DELETE /api/admin/sellers/{id}[?transferTo={idVendeur}|shop]` : un vendeur qui a encore des articles est refusé (`409 SELLER_HAS_PRODUCTS`, `details.productsCount`) sans `transferTo` ; sinon ses articles passent à un autre vendeur actif de sa ville, ou à la boutique (aucun vendeur).
- **Administrateurs** (Paramètres → Administrateurs) : `GET|POST /api/admin/admins`, `PATCH|DELETE /api/admin/admins/{id}` (propriétaires et gérants, gérés par tout super admin ; jamais son propre compte : 422 ; il reste toujours au moins un propriétaire actif : `409 LAST_OWNER`).
- **Mon compte** : `PATCH /api/admin/me` `{ name?, email?, phone? }` pour tout membre de l’équipe (livreurs compris).
- **Livreurs** (rôle `courier`, une ville) : comptes `GET|POST /api/admin/couriers`, `PATCH|DELETE /api/admin/couriers/{id}` (super admins). Un livreur n’a pas `ROLE_ADMIN` : seules son espace `/api/courier/…`, « Mon compte », le mot de passe et l’abonnement aux notifications lui sont ouverts (même connexion que l’équipe, `POST /api/admin/auth/login` ; le pare-feu `api_admin` couvre `/api/courier`).
  - `GET /api/courier/deliveries` → `{ city, available, mine, done }` : livraisons à domicile de sa ville dont le colis est prêt (`handed_to_agency`, sans livreur), les siennes en cours, les siennes livrées depuis 7 jours.
  - `GET /api/courier/deliveries/{ref}` : client et téléphone, quartier, repère, remarque, position (`directionsUrl` Google Maps), articles, photos du colis, frais à encaisser (`amountToCollect`, frais payés à la livraison).
  - `POST /api/courier/deliveries/{ref}/take|release|start|delivered` : le premier qui la prend l’a (`409 DELIVERY_TAKEN` ou 404 pour les autres) ; « rendre » seulement avant d’être parti (`409 DELIVERY_ALREADY_STARTED`) ; `start` → `in_delivery`, `delivered` → `delivered` (mêmes étapes que l’administration : client et équipe prévenus, MALOWS de l’achat versés).
  - Livreur désactivé, changé de ville ou supprimé : ses livraisons pas encore parties redeviennent libres.
  - Notifications : `delivery_available` aux livreurs actifs de la ville quand le colis d’une livraison à domicile est prêt (et de nouveau quand un livreur la rend) ; l’équipe sait quand un livreur la prend ou la rend.
- **Position du client** : `POST /api/reservations` accepte `location: { lat, lng, accuracy? }` pour une livraison à domicile (facultatif ; `422` si invalide). Fiche de l’administration : `courier` et `deliveryLocation`.
- Migration `Version20261201100000` : `reservations.courier_id`, `courier_taken_at`, `delivery_latitude`, `delivery_longitude`, `delivery_location_accuracy`.

## Administration : comptes de l’équipe (P3)

Trois rôles : **owner** (propriétaire) et **manager** (gérant) sont super admins ; **seller** (vendeur) est rattaché à Yaoundé ou à Douala et ne voit que sa ville (ses articles et ceux de sa ville sans vendeur). Les droits sont contrôlés par le serveur, pas seulement par le menu du front.

- Premier compte : `php bin/console app:create-owner` (mot de passe masqué, 10 caractères minimum).
- Vendeurs : depuis l’administration, écran « Vendeurs (Villes) » (création, ville, activation), ou `php bin/console app:create-admin --role=seller --city=Douala`. Gérant : `app:create-admin --role=manager`.
- Connexion avec l’e-mail ou le téléphone ; 5 mots de passe faux bloquent l’identifiant 15 min. Session admin séparée de celle des clients (cookie `drc_admin_refresh`, 12 h au plus).
- Mots de passe : 10 caractères au moins, ni mot de passe connu, nom de la boutique ou de la ville, suite de touches, chiffres seuls (même suivis d’une année ou de symboles), ni l’e-mail ou le téléphone du compte. Chacun change le sien dans l’administration (l’ancien est demandé, les autres sessions sont coupées).
- Un vendeur désactivé, ou dont le mot de passe change, perd l’accès immédiatement (sessions, jeton en cours et notifications coupés). Un vendeur qui change de ville emmène ses articles. Suppression refusée tant qu’il a des articles : le désactiver.
- Dépannage de n’importe quel compte (propriétaire compris) : `php bin/console app:admin:update <e-mail ou téléphone> --password | --disable | --enable`. Le dernier propriétaire actif ne peut pas être désactivé.
- Compte bloqué après 5 mots de passe faux (ou 20 depuis une même adresse IP) : attendre 15 min, ou `php bin/console cache:pool:clear cache.rate_limiter`. Un inconnu ne peut pas bloquer l’appareil d’un membre de l’équipe : chaque appareil déjà connecté a son propre compteur.

## Catalogue de l’administration et images (P4)

- Articles : création, modification, stock rapide et suppression depuis l’écran « Catalogue ». Un vendeur gère ses articles et ceux de sa ville sans vendeur ; ce qu’il crée lui est rattaché, dans sa ville. Le super admin choisit la ville (et peut rattacher un vendeur).
- Les variantes (couleur × taille) gardent leur identifiant d’un enregistrement à l’autre : paniers et réservations restent valables.
- Supprimer un article le retire de la vente partout (site, looks, recherche) ; son historique est gardé et son adresse redevient libre.
- Publication simplifiée (01/01/2027) : `POST /api/admin/products` accepte un article sans `slug` ; l’adresse est tirée du nom et rendue unique (« -2 », « -3 »…). Un `slug` donné explicitement et déjà pris reste refusé (409). Renommer un article ne change jamais son adresse.
- Catégories, sous-catégories et looks : écran « Looks & Catégories ». Retirer une sous-catégorie laisse ses articles dans la catégorie.
- Photos d’articles, de catégories et de looks : seulement celles importées sur Cloudinary, ou un chemin du site (`/images/…`).
- Images : `POST /api/admin/media` (JPEG, PNG ou WebP, 5 Mo au plus ; 60 en 10 min et 300 par jour et par compte) les envoie sur Cloudinary, dossiers `drchoco/products`, `drchoco/categories`, `drchoco/looks`. Le front y envoie les photos choisies dans l’administration. Sur l’hébergement, `upload_max_filesize` et `post_max_size` (PHP) doivent dépasser 5 Mo.

## Acomptes : payer en plusieurs fois (02/12/2026)

- Au premier paiement, le client choisit la part payée tout de suite : **20, 50, 75 ou 100 %** du total (réglage `deposit.choices`, 20 % au minimum), à payer dans le délai habituel (`reservationHoldHours`, 24 h). Montant d’une part : arrondi à la centaine de FCFA supérieure (`App\Reservation\DepositRules`). Le champ multipart `percent` accompagne la capture (absent = 100 %, ancienne app).
- Acompte validé par le super admin → statut **`deposit_paid`** (« Acompte reçu ») : le reste se paie **en une seule fois**, par Mobile Money avec une capture, au plus tard **`deposit.balanceDays` (7) jours après la réservation** (au moins 24 h si l’acompte est validé tard). L’échéance est dans `expiresAt`. Aucune préparation avant le paiement complet ; `paid_at` = paiement complet seulement.
- Reste non payé à temps (tâche `app:reservations:expire`), ou annulation **par le client** après l’acompte : **pas de remboursement**, l’acompte est rendu en **MALOWS** (1 MALOW par FCFA, mouvement `deposit`, une seule fois) et les articles sont remis en vente. Même une fois le reste payé, une annulation par le client garde l’acompte en MALOWS : seul le reste est remboursé (payer le reste puis annuler ne rend pas l’acompte en argent). Le client doit confirmer (`acceptDepositLoss: true`), sinon `409 DEPOSIT_WOULD_BE_LOST` (`details` : `amountPaid`, `coins`, `refund`). Pendant la vérification du reste, pas d’annulation. Annulation **par la boutique** : l’acompte est à rembourser (`refundAmount` ; capture jamais examinée : `refundToCheck`) ; à la demande du client (téléphone…), `cancel` avec `clientRequest: true` rend l’acompte en MALOWS.
- Reste refusé : retour à `deposit_paid` avec le motif, échéance jamais raccourcie (au moins 6 h). Validation du reste sans capture : `validate-payment` avec `expectedStatus: "deposit_paid"`.
- API : bloc `payment` dans la fiche (`stage` first/balance/paid, `percent`, `amountPaid`, `balanceDue`, `balanceDueAt`, `depositCredit`, `choices` au premier paiement), `proof.kind`/`proof.amount`, `amountPaid`/`balanceDue` dans les listes ; réglages publics `deposit` ; `PATCH /api/admin/settings` `{deposit: {choices, balanceDays}}`.
- Rappels (`app:reservations:remind`) : reste dû dans moins de 2 jours, puis dans moins de 2 h. Notifications : « Acompte validé ✓ », « Reste à payer », acompte rendu en MALOWS.
- Migrations : `Version20261202110000` (colonnes), `Version20261202120000` (textes des pages publiées : conditions générales, annulation, aide, FAQ ; seuls les passages restés ceux de départ sont remplacés). **Mettre le front en ligne avant ou en même temps que le backend.**

## Réservations et paiement Mobile Money (P5)

- Une réservation ne contient que des articles d’**une seule ville** (Yaoundé ou Douala) ; sinon `422 MIXED_CITIES`.
- **Retrait** à la boutique de cette ville (gratuit). **Livraison** : à domicile dans la ville de la boutique (prix `homeDeliveryFee` de la boutique), sinon par une **agence** choisie par le client, au prix de cette agence (champ `fee` de l’agence ; vide = prix de sa ville). Une agence peut être réservée à une boutique de départ (`departure_city`). Les boutiques (adresse, horaires, prix de livraison à domicile) sont dans les réglages publics (`shops`).
- Photo de chaque ligne : celle que le client regardait sur la fiche (`items[].image`, facultatif, 01/01/2027) si c’est une photo de cet article dans la couleur choisie, ou une photo sans couleur ; sinon la 1re photo de la couleur, puis la couverture. Une adresse étrangère à l’article est ignorée.
- Le stock est retiré à la réservation, sous verrou (deux clients ne peuvent pas prendre la dernière pièce), et remis en vente une seule fois si la réservation expire ou est annulée.
- Délai de paiement : `reservationHoldHours` (24 h) ; après un acompte, date limite du reste (voir « Acomptes »). Une réservation « en attente de validation » (preuve envoyée) n’expire jamais.
- Limites par client (P9) : 10 pièces par article et 30 par réservation, 5 réservations ouvertes (non payées ou à vérifier) et 60 pièces en tout, 10 réservations par heure et 30 par jour. Le montant confirmé par le client (`expectedTotal`) doit être encore juste, sinon `409 PRICE_CHANGED` et rien n’est réservé.
- Preuves de paiement : `POST /api/reservations/{ref}/proof` (JPEG, PNG ou WebP, 10 Mo, 12 000 pixels de côté et 40 mégapixels au plus ; 20 envois par heure et 15 captures acceptées par jour et par client). Rangées **hors du site public** dans `var/private/proofs/`, sans leurs métadonnées (GPS, appareil, images cachées), servies par des liens signés valables 1 h (`/api/media/private/proofs/{id}`). Une même image ne peut pas payer deux réservations, même légèrement modifiée (métadonnées). Effacées après 12 mois (empreinte gardée). À sauvegarder avec la base. Sur l’hébergement, `upload_max_filesize` doit dépasser 11 Mo et `post_max_size` 31 Mo (3 photos du colis).
- Routes client : `POST /api/reservations` (en-tête `Idempotency-Key`), `GET /api/reservations?status=reserved`, `GET /api/reservations?scope=active|done&page=`, `GET /api/reservations/summary`, `GET /api/reservations/{ref}`, `POST /api/reservations/{ref}/proof`, `POST /api/reservations/{ref}/cancel`. La réservation d’un autre client répond 404.
- La validation des paiements et les étapes de la boutique sont décrites ci-dessous (P6) ; les notifications push arrivent en P7 (en attendant, nouvelles réservations, preuves reçues et rappels sont écrits dans `var/log`).

### Tâches planifiées des réservations (cPanel)

- Toutes les 5 minutes : `php bin/console app:reservations:expire` (réservations non payées à l’échéance → expirées, articles remis en vente ; reste non payé après un acompte : acompte rendu en MALOWS).
- Toutes les 15 minutes : `php bin/console app:reservations:remind` (rappel, une seule fois, quand il reste moins de 2 h ; reste après un acompte : aussi 2 jours avant).

## Gestion des réservations par l’équipe (P6)

- **Qui fait quoi** : le super admin (propriétaire, gérant) voit tout, **valide ou rejette les paiements** et **annule** ; un vendeur voit seulement les réservations qui contiennent ses articles (ou des articles sans vendeur de sa ville), prépare, photographie le colis, le remet et ajoute des notes. Hors de son périmètre : 404 ; paiement ou annulation : 403.
- **Parcours** : retrait = payée → en préparation → prête en boutique (photos) → retirée ; livraison = payée → en préparation → remise à l’agence ou au livreur (photos) → en route → livrée. Le serveur refuse toute autre étape (`422 INVALID_STATUS`, `INVALID_RECEPTION_MODE`, `409 ALREADY_FINAL`). Un double clic ne crée pas de seconde étape.
- **Preuve affichée = preuve jugée** (P9) : l’écran envoie le statut et l’empreinte de la capture affichée ; si un collègue a déjà répondu ou si le client a renvoyé une capture, `409 STATE_CHANGED` et rien n’est fait. Une transaction déjà déclarée pour une autre réservation est signalée. La capture, le numéro payeur et la transaction ne sont montrés qu’aux super admins.
- **Remboursement à prévoir** : une réservation annulée après un paiement validé, ou avec une preuve jamais examinée, est signalée (`refundDue`) dans les listes, sur la fiche et par notification, jusqu’à ce qu’un super admin la close (« Remboursement fait », avec une explication gardée dans les notes internes).
- **Paiement rejeté** : le motif est montré au client, qui a **au moins 6 h** pour renvoyer une preuve (l’échéance d’origine n’est jamais raccourcie). Validation « manuelle » sans preuve possible tant que l’échéance n’est pas passée.
- **Photos du colis** : 1 à 3 photos (JPEG, PNG ou WebP, 10 Mo chacune) envoyées en `multipart` (`photos[]`), rangées hors du site public dans `var/private/packages/`, sans métadonnées, montrées à l’équipe et au client par des liens signés valables 1 h (`/api/media/private/package-photos/{id}`). À sauvegarder avec la base.
- **Annulation par la boutique** : articles remis en vente tout de suite ; le motif est affiché au client. Remboursement d’un paiement déjà validé : par Mobile Money, hors de l’application.
- Notes internes : jamais montrées au client.
- Routes : `GET /api/admin/reservations` (onglets `tab`, `status`, `receptionMode`, `city`, `shopCity`, `operator`, `q`, `page`, `pageSize`), `GET /api/admin/reservations/{ref}`, `POST …/{ref}/validate-payment`, `…/reject-payment`, `…/status`, `…/package-ready`, `…/cancel`, `…/notes`. La recherche rapide, la liste des clients (nombre de réservations, total payé) et les compteurs du tableau de bord utilisent maintenant les réservations.

## Notifications push et chiffres de ventes (P7)

- **Qui reçoit quoi** :
  - l’équipe (30/11/2026) : **chaque événement** d’une réservation, pour les super admins (propriétaire, gérants) et les vendeurs concernés, sauf le membre qui a fait l’action (« (par {nom}) » pour les autres) : nouvelle réservation, preuve reçue (« à vérifier » pour les super admins), rappel et expiration, annulation par le client ou la boutique, paiement validé ou rejeté, étapes du colis (préparation comprise), colis reçu selon le client, remboursement clos, note interne ;
  - un téléphone de l’équipe reste abonné quand la session expire ou que l’app est fermée ; il est retiré par « Se déconnecter », un changement de mot de passe, un compte désactivé ou 30 jours sans ouvrir l’administration ;
  - le client : paiement validé ou rejeté (avec le motif et la nouvelle heure limite), colis prêt (avec la photo du colis), en route, livré ou retiré, réservation bientôt expirée (2 h avant), annulée par la boutique.
- **Abonnement des appareils** : `POST /api/push/subscribe` et `/api/push/unsubscribe` (client ; le service worker peut renouveler l’abonnement avec le seul cookie de session), `POST /api/admin/push/subscribe` et `/api/admin/push/unsubscribe` (équipe). Seuls les services de push des navigateurs sont acceptés ; 10 appareils au plus par compte.
- **Envoi** : chaque notification passe par une file d’attente en base, envoyée juste après la réponse, puis par la tâche `app:push:send` (nouveaux essais en cas d’erreur passagère ; appareil désabonné supprimé). Une panne d’envoi n’annule jamais une action.
- **Clés VAPID** (une seule fois par site : en changer désabonne tous les appareils) :
  ```bash
  php bin/console app:push:vapid-keys --write=.env.local
  ```
  La clé privée reste dans `.env.local` ; la clé publique affichée va dans le front : `VITE_VAPID_PUBLIC_KEY` (au moment de construire le front). `VAPID_SUBJECT` : `mailto:` de la boutique. `PUSH_TRANSPORT=log` (développement seulement, ignoré en production) : aucune notification envoyée, écrites dans le journal.
- **Windows / XAMPP** : PHP ne trouve pas `openssl.cnf`, et le chiffrement des notifications échoue. Définir la variable d’environnement `OPENSSL_CONF=C:\xampp\php\extras\ssl\openssl.cnf` (variable Windows de l’utilisateur, puis rouvrir le terminal). Inutile sur cPanel (Linux). `php bin/console app:diagnostic` l’indique.
- **Essai** : `php bin/console app:push:test 690000001` (client) ou `app:push:test proprietaire@drchoco.cm` (équipe).
- **Chiffres de ventes** (tableau de bord et liste des vendeurs) : ventes = paiements validés, sauf réservations annulées ensuite ; chiffre d’affaires hors frais de livraison ; périodes en heure du Cameroun (aujourd’hui depuis minuit, 7, 30 et 365 jours) ; un vendeur ne voit que les ventes de ses articles.

### Tâches planifiées (cPanel)

- Chaque minute : `php bin/console app:push:send` (notifications en attente).
- Chaque heure : `php bin/console app:purge` (codes SMS, sessions, verrous, notifications de plus de 7 jours, appareils inactifs depuis 90 jours, appareils de l’équipe inutilisés depuis 30 jours, images de plus de 12 mois).

## Réglages, livraison et pages dans l’administration (P8)

Réservé au super admin (propriétaire, gérant) ; un vendeur reçoit 403. Chaque modification est visible tout de suite par les clients.

- **Réglages** (`GET`/`PATCH /api/admin/settings`, modification partielle, rien n’est enregistré si un champ est invalide) : opérateurs Mobile Money (nom et code marchand — chiffres seulement s’il est composé dans le code USSD —, code USSD qui commence par `*` ou `#`, finit par `#` et contient `{code}` et `{amount}`, image du QR code, étapes, actif ; au moins un actif ; un opérateur désactivé n’est plus proposé, mais une preuve déjà payée par lui reste acceptée), délai de paiement (1 à 72 h), taille maximale d’une capture (1 à 25 Mo, et jamais plus que la limite d’envoi de PHP), paiement des frais de livraison, numéro WhatsApp, **une boutique par ville** (`shops` : nom, adresse, horaires, lien Maps, prix de la livraison à domicile). Les changements de codes marchands sont écrits dans le journal d’audit (avant / après, auteur) ; un nouveau code marchand ou USSD sans nouvelle image **retire l’ancien QR code** (il enverrait encore l’argent à l’ancien compte) et met à jour les étapes qui le citent ; deux enregistrements simultanés ne s’écrasent pas.
- **Villes de livraison** (`/api/admin/delivery/cities`) : ajout, modification, suppression. Yaoundé et Douala (villes des boutiques) ne peuvent être ni renommées, ni masquées, ni supprimées ; une ville qui a encore des agences n’est pas supprimée (409). Une ville renommée l’est aussi dans les adresses et les profils des clients.
- **Agences** (`/api/admin/delivery/agencies`) : ajout, modification, suppression ; prix propre (vide = prix de la ville), boutique de départ (Yaoundé, Douala ou les deux), proposée aux clients ou masquée. Une agence masquée ou sans agence active : la ville n’est pas proposée à la réservation.
- **Pages** (`/api/admin/pages`) : les 9 pages légales, d’aide et la FAQ, en Markdown, publiées dès l’enregistrement ; les passages « [À COMPLÉTER …] » restants sont comptés ; les espaces insécables du français sont ajoutées.
- Textes affichés (horaires, adresses, délais, étapes) : espaces insécables du français ajoutées, comme dans les pages.
- Carnet d’adresses du client : à Yaoundé et à Douala, livraison à domicile ou par agence (selon l’agence choisie) ; ailleurs, selon la ville.

## Référencement et partage (P9)

- `https://drchoco.com/produit/{slug}` est servi par l’API : la page du front (`index.html`) avec, dans son en-tête, le titre, la description, le prix, la photo et l’adresse de l’article. WhatsApp, Facebook et Google voient donc la bonne fiche ; un article inconnu ou retiré répond 404 (avec la page du front). Le visiteur, lui, garde la même application.
- Plans du site calculés à chaque lecture : `/sitemap-index.xml` → `/sitemap.xml` (pages fixes, fichier du front), `/sitemap-categories.xml`, `/sitemap-produits.xml`.
- `SITE_URL` (`https://drchoco.com`) : toutes les adresses publiques en viennent, jamais de la requête. `FRONT_INDEX_PATH` : vide sur l’hébergement (l’`index.html` de la racine du site est lu) ; en développement, chemin complet de `dist/index.html`.

## Sécurité (P9)

- **Journal d’audit** : `var/log/audit-AAAA-MM-JJ.log`, une ligne JSON par action sensible (connexions de l’équipe et refus, codes marchands avant / après, comptes, prix, stocks, suppressions, paiements validés ou rejetés, annulations, clients bloqués ou effacés, numéros verrouillés). 400 jours, sans donnée de client en clair.
- **Clients** : `php bin/console app:customer <téléphone>` avec `--block [--reason=…]`, `--unblock`, `--close-sessions` (téléphone volé), `--export=fichier.json` (droit d’accès) ou `--erase` (droit à l’effacement : compte et adresses supprimés, réservations rendues anonymes, montants gardés ; refusé tant qu’une réservation est en cours ou qu’un remboursement est à prévoir). Blocage aussi dans l’administration (écran « Clients », super admin) : sessions et notifications coupées aussitôt.
- **Catégories** : 30 au plus ; une catégorie sans article en vente peut être retirée par un super admin.
- **Disque plein** : aucune image n’est enregistrée sous 200 Mo libres (`507 STORAGE_FULL`), et la connexion de l’équipe est refusée si les compteurs d’essais ne peuvent plus être écrits (jamais d’essais sans limite).
- **Corps des requêtes** : 64 Ko (1 Mo pour les formulaires longs de l’administration), 120 écritures par minute et par membre de l’équipe, 60 par client.
- Le mode développement refuse tout visiteur extérieur ; la production refuse de démarrer sans `APP_SECRET` solide.

## Application Gestion (21/12/2026)

Application installable `drchoco.com/gestion` (front : `vite.gestion.config.ts`, publiée dans `dist/gestion`). Même connexion que l’équipe (`POST /api/admin/auth/login`, cookie `drc_admin_refresh`) ; le pare-feu `api_admin` couvre `/api/gestion`. Détail des routes : `docs/CONTRAT_API_GESTION.md` du front.

**Qui fait quoi (revu le 21/12/2026)** : une seule administration. La **caissière** enregistre tout dans l’application Gestion (ventes, fournisseurs, partenaires, versements, vérification d’un code). Le **gérant et le propriétaire** consultent dans l’administration (`/admin/gestion`, « Gestion de la boutique ») et y créent les caissières (`/admin/caissieres`, « Caissières ») ; le serveur refuse toute écriture sur `/api/gestion` qui ne vient pas d’une caissière, sauf les comptes des caissières. Accès (`security.yaml`) : `cashiers`, `reports`, `events` → super admins ; `push/` → caissière ; autres lectures → caissière ou super admin ; autres écritures → caissière.

- **Caissière** (rôle `cashier`, une ville, Yaoundé par défaut) : `ROLE_CASHIER` seulement, aucun accès à l’administration. Sa session dure jusqu’au prochain 4 h du matin, heure du Cameroun (`App\Gestion\CashierShift`), au lieu de 12 h : elle se connecte une fois en arrivant. Comptes créés par le gérant ou le propriétaire dans l’administration (`/api/gestion/cashiers`), jamais supprimés (désactivés). Elle voit ses ventes jour par jour (`GET /api/gestion/sales?date=` : les siennes seulement).
- **Caisse** : `POST /api/gestion/sales`, identifiant créé par l’appareil (une vente envoyée deux fois n’est comptée qu’une fois ; ventes faites hors connexion acceptées avec leur heure). Articles tapés à la main (nom, quantité, prix), espèces, Orange Money ou MTN MoMo. Annulation par la caissière seulement (ses ventes), à tout moment : motif facultatif dans les 15 minutes qui suivent la vente, obligatoire ensuite (`reasonRequiredFrom` dans la réponse). L’administration ne fait que lire. Depuis le 31/12/2026 : **numéro de vente** `V-000123` (donné par le serveur à l’arrivée de la vente, colonne unique `gestion_sales.number`), **caissière du jour** (`operatorName`, la personne qui tient la caisse : le compte est partagé ; « Par caissière » regroupe par elle) et **téléphone du client** facultatif (`customerPhone`).
- **Vérifier** (`GET /api/gestion/verify?code=`, lecture seule, toute la plateforme) : numéro de commande (RES-…), numéro de vente (V-…), téléphone (compte DR Choco de la personne, ses commandes en ligne par téléphone ou par compte, ses achats en boutique) ou 6 derniers caractères d’un numéro de transaction. `GET /api/gestion/customers?phone=` : la caisse affiche « Client inscrit : Junior M. ». 30 recherches par minute pour chacune ; prénom et initiale, téléphone masqué, jamais d’adresse ni de capture.
- **Fournisseurs et boutiques partenaires** (enregistrés par la caissière, lus par les super admins) : fiches, marchandises avec échéances, versements (les échéances les plus anciennes d’abord ; avance seulement si elle est demandée), annulations avec motif. Tout est inscrit dans `gestion_events` (historique jamais effacé).
- **Rapports** (super admins) : `GET /api/gestion/reports?period=day|week|month|quarter|year&date=&city=` (périodes du calendrier, heure du Cameroun). Boutique, site et total côte à côte : `online` et `previousOnline` comptent les commandes du site payées sur la période (`paid_at`, statuts payés, prix des articles réservés, comme les chiffres du tableau de bord). Historique `GET /api/gestion/events`.
- **Rappel des échéances** : tâche `app:gestion:echeances`, toutes les heures ; elle n’envoie qu’une fois par jour, à partir de 7 h. Notification sur la tablette de la caissière (`/api/gestion/push/subscribe`, réservé aux caissières ; `push_subscriptions.app = 'gestion'`) et sur les appareils de l’administration du gérant et du propriétaire (type `gestion_dues`, page `/admin/gestion`). `--dry-run` montre le message sans rien envoyer, `--force` renvoie le jour même.
- **Espace en ligne des fournisseurs et partenaires** (01/01/2027) : `drchoco.com/espace-pro`, connexion comme un client (téléphone et code ; routes `/api/pro/*`, jeton client, aucun changement dans `security.yaml`). La caissière donne l’accès depuis la fiche (`POST /api/gestion/contacts/{id}/portal`, numéro mobile du Cameroun) ; le fournisseur ou la boutique ne voit que sa fiche (sans la note interne). Chaque marchandise ou versement enregistré pendant que l’espace est ouvert attend sa confirmation (« C’est exact », « J’ai reçu ») ; « J’ai reçu » crée un **reçu** numéroté `R-000001` (colonne unique `gestion_payments.receipt_number`). « Pas reçu » avec explication : notification à la caissière (`gestion.pro`) et au gérant et au propriétaire (`gestion_alert`). Versement d’un fournisseur non confirmé : compté, marqué « à confirmer ». Boutique partenaire : elle envoie son versement avec la photo de la preuve (`origin = 'contact'`), compté seulement une fois vérifié par la caissière (reçu à ce moment-là) ; un versement enregistré à la caisse a son reçu tout de suite. Photos dans `var/private/gestion-proofs/` (hors du dossier public, métadonnées retirées), servies par lien signé d’une heure (`/api/media/private/gestion-proofs/{id}`). Rappel une fois après 3 jours sans réponse, par la tâche `app:gestion:echeances` existante, entre 7 h et 20 h. Notifications push seulement (type `pro_update` sur le téléphone du fournisseur). Détail : `docs/CONTRAT_API_GESTION.md` § 7 du front. Migration `Version20270101100000` (ajouts seulement).
- **Rappel aux fournisseurs et partenaires eux-mêmes** : interface `App\Gestion\Reminder\ContactReminderChannel`, aucun moyen d’envoi branché. Pour l’e-mail, un SMS ou WhatsApp : une classe qui l’implémente et une ligne dans `config/services.yaml`.
- Migrations `Version20261221100000` (ventes), `Version20261221110000` (fiches, marchandises, échéances, versements, historique), `Version20261221120000` (`push_subscriptions.app`).
- Réglages modifiés : `config/packages/security.yaml` (pare-feu et accès) et `config/packages/rate_limiter.yaml` (`gestion_verify`).

## Production

### Réglages (`.env.local` sur le serveur, droits 600)

| Variable | Valeur |
|---|---|
| `APP_ENV`, `APP_DEBUG` | `prod`, `0` |
| `APP_SECRET` | une nouvelle valeur : `php -r "echo bin2hex(random_bytes(32));"` (jamais celle d’un autre projet) |
| `DATABASE_URL` | base du site, avec la vraie version du serveur (`serverVersion=…`, donnée par `SELECT VERSION()`) |
| `JWT_PASSPHRASE` + `config/jwt/*.pem` | mêmes clés et même phrase qu’aujourd’hui |
| `CORS_ALLOW_ORIGIN` | `'^https://drchoco\.com$'` |
| `SITE_URL`, `DEFAULT_URI` | `https://drchoco.com` |
| `OTP_WEBOTP_HOST` | `drchoco.com` |
| `CLOUDINARY_URL`, `TWILIO_*`, `ADMIN_PHONE_NUMBER` | comptes réels |
| `WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN`, `WHATSAPP_TOKEN` | connexion par WhatsApp (section plus haut) |
| `VAPID_*` | `php bin/console app:push:vapid-keys --write=.env.local`, puis `VAPID_SUBJECT=mailto:…` |
| `SYMFONY_TRUSTED_PROXIES`, `SYMFONY_TRUSTED_HEADERS` | **seulement** si un relais (Cloudflare, nginx) est devant PHP et que l’hébergeur ne rétablit pas l’adresse du visiteur : plages du relais (jamais `0.0.0.0/0`) et `x-forwarded-for,x-forwarded-proto`. Sinon toutes les limites par adresse IP visent le relais |
| `PUSH_EXTRA_HOSTS`, `APP_DEV_HOSTS`, `OTP_SMS_TRANSPORT`, `PUSH_TRANSPORT` | absentes |

### Installer, puis mettre à jour

```bash
cd ~/dr_choco_back                                  # hors de public_html ; seul public/ est exposé (lien public_html/_api)
composer install --no-dev -o
php bin/console doctrine:migrations:migrate -n
php bin/console cache:clear --env=prod              # sans cette ligne, chaque page répond 500 après une mise à jour
php bin/console app:diagnostic --production         # échoue si un réglage manque
chmod 711 . && chmod 755 public && chmod 700 config var src data migrations && chmod 600 .env.local config/jwt/*.pem
```

Première installation seulement, avant le diagnostic : `app:seed` (catégories, livraison, pages, réglages) et `app:create-owner`.

### Tâches planifiées (cPanel)

Remplacer `php` par le PHP de la version choisie (par exemple `/usr/local/bin/ea-php83`), version 8.3 ou plus : PHP 8.2 ne reçoit plus de correctifs après le 31 décembre 2026.

```cron
* * * * *    cd ~/dr_choco_back && php bin/console app:push:send >/dev/null
*/5 * * * *  cd ~/dr_choco_back && php bin/console app:reservations:expire >/dev/null
*/15 * * * * cd ~/dr_choco_back && php bin/console app:reservations:remind >/dev/null
17 * * * *   cd ~/dr_choco_back && php bin/console app:purge >/dev/null
5 * * * *    cd ~/dr_choco_back && php bin/console app:gestion:echeances >/dev/null
```

Les erreurs restent envoyées par e-mail (seule la sortie normale est supprimée).

### Points de l’hébergement à vérifier

- LiteSpeed au lieu d’Apache : vérifier que `https://drchoco.com/_api/` répond 404 et que `/produit/…` montre la bonne fiche (règles `REDIRECT_STATUS`, `<If>`).
- Un nouveau `public_html/.htaccess` efface les lignes ajoutées par « MultiPHP Manager » : les remettre.
- MariaDB 11.6.2 ou plus : `innodb_snapshot_isolation=OFF` (ou tester deux réservations simultanées).
- `upload_max_filesize` > 11 Mo et `post_max_size` > 31 Mo.
- Sauvegardes : base **et** `var/private`.

## Brancher le front sur cette API

Dans le front (`.env.local`) :

```env
VITE_API_MOCK=true
VITE_API_BASE_URL=/api
VITE_DEV_API_PROXY=http://127.0.0.1:8000
VITE_API_REAL_ROUTES=/categories,/products,/search,/looks,/settings/public,/delivery,/pages,/cart/validate,/client-errors,/auth,/me,/favorites
```

Réservations (P5) : ajouter `/reservations,/media`.

Administration (P3, P4 et P6) : ajouter `/admin/auth,/admin/sellers,/admin/customers,/admin/search,/admin/dashboard,/admin/products,/admin/categories,/admin/looks,/admin/media,/admin/reservations`.

Notifications push (P7) : ajouter `/push,/admin/push`, construire le front avec `VITE_PWA_ENABLED=true` et `VITE_VAPID_PUBLIC_KEY` = la clé publique du serveur.

Réglages, livraison et pages (P8) : ajouter `/admin/settings,/admin/delivery,/admin/pages`.

- `VITE_DEV_API_PROXY` relaie `/api` du serveur Vite vers cette API : même domaine, comme en production, indispensable au cookie de session.
- **Bascule progressive** : les routes listées dans `VITE_API_REAL_ROUTES` partent vers l’API, le reste reste simulé (tant que `/reservations` est simulé, les mocks montrent les réservations de démonstration).
- **Tout réel** : `VITE_API_MOCK=false` (tous les écrans utilisent alors l’API).

## Tests

```bash
# .env.test.local doit contenir JWT_PASSPHRASE (jamais versionné)
php bin/console doctrine:database:create --env=test
php bin/console doctrine:migrations:migrate --env=test -n
php bin/phpunit
```

## Règles du projet

- Toute erreur renvoie `{ "code", "message", "details"? }` en français (contrat §2.2).
- Les dates sont en UTC ; les montants en entiers FCFA.
- Aucun secret dans le dépôt : `.env.local`, `.env.*.local` et `config/jwt/*.pem` sont ignorés par git.
