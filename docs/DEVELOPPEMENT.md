# Développer le module ComNpay

Ce document s'adresse à qui veut modifier le module. Pour l'installer et l'utiliser, voir le [README](../README.md).

Le développement se fait dans la branche `outillage`. Elle porte le module à sa racine, comme `main` et `develop`, et y ajoute ce qui sert à le développer : cet environnement Docker, les tests, cette documentation et les automatismes. Les branches `main` et `develop`, elles, ne contiennent que le module ; un automatisme l'extrait d'`outillage` (voir [CONTRIBUTING.md](../CONTRIBUTING.md)).

```sh
git clone https://github.com/Harrylepap/comnpay-prestashop.git
cd comnpay-prestashop
git switch outillage
```

## Démarrer

```sh
docker compose up -d
# Attendre la fin de l'installation automatique de PrestaShop (quelques minutes au premier lancement) :
docker compose logs -f prestashop
# Installer le module :
docker compose exec prestashop php bin/console prestashop:module install comnpay
```

| Quoi | Où |
|---|---|
| Boutique | http://localhost:8080 |
| Back-office | http://localhost:8080/admin-dev |
| Identifiants admin | `admin@example.com` / `Comnpay#Dev2026` |
| Base MariaDB | `localhost:3307`, base/utilisateur/mot de passe `prestashop` |
| E-mails de la boutique | http://localhost:8025 (Mailpit, voir plus bas) |

Ces valeurs se surchargent dans un fichier `.env` (modèle : `.env.example`).

La racine du dépôt est montée dans le conteneur à l'emplacement du module (`modules/comnpay`) : toute modification du code est visible immédiatement. Après un changement de version du module : `docker compose exec -u www-data prestashop php bin/console prestashop:module upgrade comnpay --env=prod --no-debug`. Sans `--env=prod --no-debug`, la commande de PrestaShop peut échouer en mode développement sur un avertissement interne (« Undefined array key "number_upgraded" »), même avec un script de mise à jour vide.

Pour repartir de zéro : `docker compose down -v`.

## Configurer le module

Back-office → Modules → ComNpay → Configurer :

- **Général** : environnement actif (homologation ou production), libellé affiché au client, état de la commande payée.
- **Types de paiement** : débit immédiat ou pré-autorisation, paiement en 3 fois (avec panier minimal et maximal), transmission des données du client à ComNpay.
- **Remboursements et encaissements** : état de la commande remboursée, remboursement automatique lors d'un avoir PrestaShop, profils autorisés, plafond par remboursement.
- **Homologation / Production** : numéro de TPE, clé secrète, adresses de la page de paiement et de l'API.
- **Journalisation** : niveau et durée de conservation.

Le menu **Paiement** du back-office contient trois écrans :

- **Tableau de bord ComNpay** : montant encaissé, remboursé et net, paiements acceptés, panier moyen, taux d'acceptation, refus, paiements sans réponse, pré-autorisations à encaisser, encaissements par jour. Filtres par période, environnement et devise. Une alerte signale les paiements sans notification depuis plus de 30 minutes, avec un bouton pour les vérifier auprès de ComNpay.
- **Transactions ComNpay** : toutes les tentatives de paiement, avec filtres, export CSV, lien vers la commande et action « Vérifier » sur chaque ligne.
- **Journaux ComNpay** : tous les échanges tracés par le module.

## Fonctionnement d'un paiement

1. Le client choisit ComNpay : le contrôleur `redirect` enregistre une transaction `pending` et poste un formulaire signé vers la page de paiement ComNpay.
2. ComNpay notifie la boutique sur le contrôleur `ipn`. La signature est vérifiée, puis la commande est créée. **Le traitement des notifications est le seul endroit où une commande est créée.**
3. Le client revient sur le contrôleur `return`, qui affiche l'état lu en base et l'envoie vers la confirmation de commande dès qu'elle existe.

**Idempotence.** Chaque changement d'état de transaction est un `UPDATE … WHERE status = …`. Une notification rejouée ou reçue en double trouve la transaction déjà traitée et reçoit un `200` sans effet. Une commande déjà existante pour le panier n'est jamais recréée. Un échec technique rend la transaction à l'état `pending` et répond `500`.

**Journalisation.** Tous les échanges sont écrits dans la table `comnpay_log`. La signature, les clés, les données de carte et les données personnelles du client y sont masquées. Les erreurs sont aussi remontées dans les logs natifs de PrestaShop.

### États d'une transaction

| État | Sens |
|---|---|
| `pending` | le client est parti payer, aucune réponse encore |
| `processing` | une notification est en cours de traitement |
| `paid` | payé, commande créée |
| `authorized` | pré-autorisation acceptée, commande créée, encaissement à faire |
| `refused` | paiement refusé |
| `abandoned` | aucune trace chez ComNpay après 24 h |
| `cancelled` | pré-autorisation annulée sans encaissement |
| `error` | incohérence (montant différent), à traiter à la main |

## Rattrapage des paiements sans notification

Si la notification de ComNpay n'arrive pas, le module demande lui-même à ComNpay ce qu'il est advenu du paiement (API `/rest/payment/find`) et fait passer la réponse par le traitement normal des notifications. Trois déclencheurs :

- **au retour du client** : s'il revient avant la notification, la vérification est faite après une courte attente ;
- **par une tâche planifiée** : l'URL de rattrapage affichée dans la configuration et sur le tableau de bord est à faire appeler toutes les 5 à 15 minutes. Elle traite les paiements sans réponse depuis plus de 10 minutes et moins de 7 jours ;
- **à la main** : action « Vérifier » d'une transaction, ou bouton du tableau de bord.

Règles appliquées à la réponse de ComNpay :

| Ce que ComNpay connaît | Résultat |
|---|---|
| un débit accepté du bon montant | commande créée |
| un débit accepté d'un autre montant | état `error`, aucune commande |
| seulement des refus, depuis plus de 30 minutes | `refused` |
| une transaction encore en cours | on attend |
| rien, depuis plus de 24 h | `abandoned` |
| rien, depuis moins de 24 h | on attend |

La vérification d'une transaction déjà payée reprend aussi les remboursements saisis directement dans le back-office ComNpay.

**En local**, ComNpay ne peut pas joindre `localhost`. Le rattrapage au retour du client rend ce point sans conséquence : la commande est créée dès que le client revient.

### Simuler la notification (homologation uniquement)

Le réglage « Simuler la notification (IPN) » fait valider la commande par le module lui-même au retour du client, quand ComNpay n'a rien confirmé. Il sert à tester le parcours sans saisir de carte. Il n'agit que si la boutique **et** la transaction sont en homologation, et il est désactivé d'office quand on passe la boutique en production. Ne pas l'activer sur une boutique ouverte au public : le retour du client n'est pas signé par ComNpay.

### Recevoir les vraies notifications sur un poste local

ComNpay ne peut pas joindre `localhost` : il répond `403 (Forbidden)` à chaque tentative, visible dans l'historique des appels d'IPN de son espace marchand. Pour voir arriver de vraies notifications, l'environnement Docker fournit un tunnel Cloudflare jetable, sans compte ni nom de domaine.

1. Démarrer le tunnel et relever son adresse :
   ```bash
   docker compose --profile tunnel up -d
   docker compose logs tunnel | grep trycloudflare.com
   ```
2. Dans la configuration du module, section **Homologation**, saisir cette adresse dans « Adresse publique de notification (IPN) ».
Le module annonce alors cette adresse à ComNpay, à la place du domaine de la boutique. L'historique des appels d'IPN, dans **Paramétrage → Mes URLs** de l'espace marchand ComNpay, montre le code de réponse de chaque notification.

Déclarer le domaine du tunnel dans « Autoriser un domaine pour IPN » n'a pas été nécessaire lors des essais : les notifications sont arrivées sur un domaine jamais déclaré.

L'adresse change à chaque démarrage du tunnel : il faut alors reprendre l'étape 2. Tant qu'il tourne, la boutique locale est joignable depuis Internet. L'arrêter à la fin des essais : `docker compose --profile tunnel down` arrête tout, `docker compose stop tunnel tunnel-relais` le tunnel seul.

Le service `tunnel-relais` présente à PrestaShop le domaine de la boutique. Sans lui, PrestaShop redirige toute requête arrivée sous un autre domaine que le sien, et la notification n'atteint jamais le module.

Le réglage est ignoré en production.

## Types de paiement

- **Débit immédiat** (par défaut).
- **Pré-autorisation** : la carte est autorisée à la commande, qui prend l'état « Paiement autorisé, à encaisser (ComNpay) ». L'encart ComNpay de la fiche commande permet d'encaisser tout ou partie du montant, ou d'annuler. Chaque action passe par une fenêtre de confirmation qui rappelle le client, la commande et le montant.
  - Après un encaissement partiel, le paiement de la commande est ramené au montant encaissé (`CaptureService::recordCapturedPayment`). Le total de la commande ne change pas ; le reliquat est libéré par ComNpay et ne peut plus être encaissé.
  - Une clôture faite dans l'espace marchand ComNpay est reprise par la tâche planifiée (`CaptureService::syncWithGateway`), au plus une fois par heure et par dossier, et par le lien « Vérifier » de la liste des transactions. Le montant retenu est celui des débits du dossier (`transactions[].amount`), pas celui de l'autorisation.
  - Une pré-autorisation ni encaissée ni annulée après le délai réglé (5 jours par défaut, 0 pour désactiver) déclenche une alerte par e-mail, une seule fois par commande. La durée de validité d'une autorisation chez ComNpay n'est pas connue du module.
- **Paiement en 3 fois** : proposé comme moyen de paiement distinct quand le panier est dans la fourchette configurée. L'échéancier est présenté au client par ComNpay. Doit être activé sur le contrat ComNpay. ComNpay le refuse en dessous de 50 € : le module ne le propose jamais sous ce montant.

### Suivi des échéances du paiement en 3 fois

À la commande, ComNpay ne débite que la première échéance ; les deux suivantes sont débitées à un mois d'intervalle. La commande est créée dès la première échéance, pour son montant total, à l'état « Payé en 3 fois, échéances en cours (ComNpay) » (réglable). Cet état compte comme un paiement : la commande est facturable et entre dans les ventes. Elle passe à l'état payé quand la dernière échéance est débitée, sauf si elle a changé d'état entre-temps (expédition, par exemple).

Le module relit l'échéancier chez ComNpay (API `/rest/pnfFile/find`) :

- dès que le paiement est confirmé ;
- par la tâche planifiée de rattrapage, quand une échéance arrive à sa date ;
- à la main, par l'action « Vérifier » de la transaction.

L'échéancier s'affiche dans l'encart ComNpay de la fiche commande. Une échéance refusée par la banque est écrite en erreur dans les journaux (et dans les logs PrestaShop) et signalée par une alerte sur le tableau de bord. Le module ne change pas l'état de la commande dans ce cas : la marchandise est en général déjà partie, la suite relève du recouvrement.

Sur le tableau de bord, le « montant encaissé » d'un paiement en 3 fois ne compte que les échéances réellement débitées ; une tuile « Échéances à venir » donne le reste à percevoir.

Avec le réglage « Transmettre les données du client », le module envoie nom, e-mail, adresses, ancienneté du compte et nature de la livraison (champs `customer`, `cardholderAccount`, `caddy`). ComNpay s'en sert pour l'authentification 3-D Secure v2 et pour relancer par e-mail un paiement non abouti.

## Remboursement

Sur la fiche d'une commande payée par ComNpay, l'encart ComNpay ouvre une fenêtre de remboursement : récapitulatif (client, commande, montants), montant, motif obligatoire, et bouton reprenant le montant et le nom du client. Plusieurs remboursements partiels sont possibles tant que leur total ne dépasse pas le montant payé. Quand tout est remboursé, la commande passe à l'état choisi dans la configuration.

- Le module appelle l'API marchande ComNpay (`/rest/payment/refund`, https://docs.comnpay.com/api.html).
- Une demande soumise deux fois (double clic, rechargement) n'est envoyée qu'une fois.
- Si ComNpay ne répond pas clairement, le remboursement est marqué « À vérifier » : son montant reste réservé jusqu'à ce qu'un employé, ou la vérification auprès de ComNpay, tranche.
- **Paiement en 3 fois** : seules les échéances déjà débitées sont remboursables. ComNpay refuse au-delà (code 261, vérifié en homologation le 30/11/2026), et un remboursement n'annule pas les échéances à venir : celles-ci s'arrêtent dans le back-office ComNpay.
- ComNpay peut refuser, par exemple avec le code 263 « Solde journalier insuffisant » (le TPE doit avoir encaissé dans la journée) ou 264 « Délai de recrédit dépassé ».
- **Droits** : le réglage « Profils autorisés » limite qui peut rembourser et encaisser ; le plafond limite le montant d'un remboursement. Le SuperAdmin n'est ni filtré ni plafonné.
- **Avoir PrestaShop** : avec le réglage « Rembourser via ComNpay lors d'un remboursement PrestaShop », créer un avoir (remboursement partiel ou retour produit) recrédite le même montant sur la carte du client. PrestaShop gère l'avoir et la remise en stock. Rien n'est recrédité si l'avoir donne lieu à un bon de réduction. Si ComNpay refuse, l'avoir existe quand même : un message d'erreur le signale.

## E-mails

Le module envoie deux familles de messages, chacune désactivable dans la section « E-mails » de la configuration. Un message donné n'est jamais envoyé deux fois, et un échec d'envoi n'interrompt jamais un paiement.

**Alertes au commerçant**, envoyées à l'adresse de la boutique ou à l'adresse réglée dans le module :

| Alerte | Déclencheur |
|---|---|
| Échéance de paiement en 3 fois en échec | une échéance présentée à la banque est refusée |
| Paiement d'un montant inattendu | ComNpay a encaissé un autre montant que celui de la commande |
| Paiement accepté mais commande non créée | PrestaShop n'a pas pu créer la commande d'un paiement accepté |
| Remboursement à vérifier | ComNpay n'a pas répondu clairement à une demande de remboursement |
| Avoir créé mais client non remboursé | un avoir PrestaShop n'a pas pu être remboursé par ComNpay |

Un paiement simplement abandonné par le client ne déclenche pas d'alerte : c'est le cas courant, pas un incident.

**Messages au client**, dans la langue de sa commande (français ou anglais), en plus de la confirmation de commande de PrestaShop :

- pré-autorisation : la carte est autorisée et sera débitée à l'expédition ;
- paiement en 3 fois : dates et montants des trois échéances.

Les modèles sont dans `mails/<langue>/`. Pour ajouter une langue, y déposer les six fichiers traduits et ajouter les objets dans `src/Service/Notifier.php`.

### Lire les e-mails en développement

Le docker-compose démarre Mailpit, qui capture les e-mails sans rien envoyer à l'extérieur. Pour que PrestaShop l'utilise (à faire une fois) :

```sh
for kv in "PS_MAIL_METHOD 2" "PS_MAIL_SERVER mailpit" "PS_MAIL_SMTP_PORT 1025" "PS_MAIL_SMTP_ENCRYPTION off"; do
  set -- $kv
  docker compose exec -u www-data prestashop php bin/console prestashop:config set "$1" --value "$2" --env=prod --no-debug
done
```

Les messages se lisent ensuite sur http://localhost:8025.

## Langues

Les textes du module sont écrits en anglais dans le code et traduits en français dans `translations/fr.php`. Le back-office et les pages vues par le client suivent la langue de l'employé ou du client ; toute autre langue affiche l'anglais.

| Élément | Où se trouve la traduction |
|---|---|
| Textes des écrans et des pages | `translations/fr.php` (clés historiques de PrestaShop) |
| Libellés des moyens de paiement | réglage par langue dans la configuration du module |
| Noms des onglets et des états de commande | constantes `TAB_NAMES` et `ORDER_STATE_NAMES` de `comnpay.php` |
| E-mails | `mails/<langue>/` et objets dans `src/Service/Notifier.php` |

Pour ajouter une langue : copier `translations/fr.php` sous le code de la langue et en traduire les valeurs, ajouter la langue aux constantes ci-dessus et aux e-mails. Un test vérifie qu'aucun texte du code n'est resté en français et que chacun a sa traduction.

Les messages des journaux et les commentaires du code restent en français.

## Rapprocher ComNpay et PrestaShop

Le « Transaction number » affiché dans le back-office ComNpay est le « N° de transaction ComNpay » du module, au format `<n° de panier>-<8 caractères>`.

- De ComNpay vers la commande : Paiement → Transactions ComNpay, filtrer sur ce numéro ; la colonne Commande mène à la fiche commande.
- De la commande vers ComNpay : le même numéro est l'« ID de transaction » du paiement sur la fiche commande, et il figure dans l'encart ComNpay.

## Tests automatisés

```sh
docker compose exec -u www-data prestashop php modules/comnpay/tests/run.php
docker compose exec -u www-data prestashop php modules/comnpay/tests/run.php --with-orders
```

Les tests couvrent la signature, le formulaire, le masquage du journal, les règles de rattrapage, l'unicité du traitement d'une transaction, les notifications, le remboursement, la pré-autorisation, les droits et la simulation. Ils n'appellent jamais ComNpay : l'API est remplacée par une doublure. Les lignes qu'ils créent portent une référence `TEST-…` et sont supprimées à la fin. L'option `--with-orders` ajoute les tests qui créent de vraies commandes, lesquelles restent dans la boutique.

## Contribuer

Le parcours d'une modification, de la branche de fonctionnalité à la version publiée, est décrit dans [CONTRIBUTING.md](../CONTRIBUTING.md).

## Ce que contient l'archive distribuée

`comnpay.zip` est le contenu de la branche `main`, dans un dossier `comnpay`. Il est construit et publié automatiquement à chaque fusion dans `main`. Dans cette branche-ci, `.gitattributes` marque `export-ignore` tout ce qui est outillage : c'est cette liste qui définit ce qui part vers `develop`.

## Protocole ComNpay

Le protocole est isolé dans `src/Gateway/` : `Signer.php` (champ `sec`), `HostedPage.php` (formulaire et notification), `RestClient.php` (API marchande).

| Élément | État de la vérification |
|---|---|
| Formulaire signé, types D, PA et P3F | accepté par la page d'homologation (30/11/2026) |
| Signature d'une notification réelle, paiement accepté | reconnue (27/11/2026) ; commande créée par une notification réelle, pour un débit, une pré-autorisation et un 3 fois (30/11/2026) |
| Remboursement total et partiel | accepté par l'API d'homologation (30/11/2026) |
| Recherche de transaction (rattrapage) | vérifiée sur de vrais paiements d'homologation (30/11/2026) |
| Notification d'un paiement refusé | reçue et traitée : abandon, authentification refusée, délai trop court entre deux paiements (30/11/2026) |
| Paiement complet avec les noms de champs de la documentation | débité et rattrapé au retour du client (30/11/2026) |
| Pré-autorisation : ouverture, rattrapage, encaissement total | vérifiés en homologation (30/11/2026) |
| Pré-autorisation : annulation, encaissement partiel | acceptés par l'API d'homologation (30/11/2026) ; encaissement partiel soumis depuis la fiche commande du back-office |
| Pré-autorisation close dans l'espace marchand ComNpay | encaissement partiel et annulation repris par la tâche planifiée, en homologation (30/11/2026) |
| Paiement en 3 fois | payé, notifié et rattrapé en homologation (30/11/2026) ; la notification porte le montant de la première échéance ; refus sous 50 € et pour une carte expirant trop tôt |
| Échéancier du 3 fois | lu chez ComNpay sur un vrai dossier (30/11/2026) ; échéance refusée jamais observée en réel |
| Remboursement d'un paiement en 3 fois | refusé au-delà du montant débité, accepté en deçà (30/11/2026) |
| E-mails | reçus et relus dans Mailpit (30/11/2026) ; jamais envoyés par un vrai serveur de messagerie |

## Pas fait

- **Paiement en un clic (alias) et abonnement.** L'API de débit par alias demande la saisie du cryptogramme sur le site marchand et son usage est soumis à validation par ComNpay. L'abonnement suppose une notion de produit récurrent que PrestaShop n'a pas en standard.
- **Autres devises que l'euro** : ComNpay n'encaisse qu'en euros. Le module ne se propose pas pour un panier dans une autre devise, même si elle est cochée pour lui dans PrestaShop (`Comnpay::supportsCurrency`, `Settings::CURRENCY`).

### Multiboutique

Chaque boutique peut avoir son terminal et sa clé : les réglages se saisissent dans le contexte de la boutique voulue, comme pour tout module. Une transaction garde la boutique où elle est née (`comnpay_transaction.id_shop`), et chaque traitement se place d'abord dans cette boutique (`Settings::enterShop`) : la tâche planifiée et le back-office tournent souvent dans une autre, et liraient sinon les identifiants de la mauvaise.

Vérifié sur PrestaShop 9 avec deux boutiques aux terminaux différents (01/12/2026) : notification reçue sur l'adresse de la seconde boutique, puis notification d'une boutique traitée depuis l'autre ; la commande est créée dans la bonne boutique et une signature faite avec la clé de l'autre boutique est rejetée. Avant la version 0.7.7, c'était l'inverse.

Non vérifié : le tunnel de commande d'une seconde boutique dans un navigateur, et un groupe de boutiques partageant les commandes. Les écrans Tableau de bord, Transactions et Journaux montrent toutes les boutiques, sans filtre.
- **PrestaShop 1.7** : non pris en charge. Le module demande PrestaShop 8 et PHP 8.1.

PrestaShop 9 est pris en charge depuis la version 0.7.6 : la suite de tests y passe (9.0.3, PHP 8.4), et un paiement, une notification et un remboursement y ont été faits en homologation (01/12/2026). Pour lancer une seconde boutique en PrestaShop 9 à côté de la première :

```bash
PS_VERSION=9.0-apache PS_PORT=8090 DB_PORT=3317 MAILPIT_PORT=8035 PS_DOMAIN=localhost:8090 docker compose -p comnpay-ps9 up -d db prestashop
```
