# ComNpay pour PrestaShop

Module de paiement par carte bancaire [ComNpay](https://www.comnpay.com) (Afone Paiement) pour PrestaShop 8.

Vos clients paient sur la page sécurisée de ComNpay ; vous suivez, encaissez et remboursez depuis votre back-office PrestaShop.

## Ce que fait le module

- **Paiement par carte** sur la page hébergée ComNpay, avec authentification 3-D Secure.
- **Trois modes d'encaissement** : débit immédiat, pré-autorisation (vous encaissez à l'expédition), paiement en 3 fois.
- **Remboursement** total ou partiel depuis la fiche commande, y compris lors d'un avoir PrestaShop.
- **Rattrapage automatique** : si la notification de ComNpay n'arrive pas, le module va chercher lui-même le résultat du paiement. Un client débité a toujours sa commande.
- **Suivi des échéances** du paiement en 3 fois.
- **Tableau de bord** : montants encaissés, remboursés, taux d'acceptation, paiements à surveiller.
- **Alertes par e-mail** quand un paiement demande votre attention.
- **Journal** de tous les échanges avec ComNpay, données sensibles masquées.
- Interface en **français** et en **anglais**.

## Prérequis

- PrestaShop 8.0 ou supérieur.
- PHP 8.1 ou supérieur.
- Un contrat ComNpay : un numéro de TPE et sa clé secrète. Pour vos essais, un compte d'homologation se crée sur [homologation.comnpay.com](https://homologation.comnpay.com/inscription.html).

## Installation

1. Téléchargez **`comnpay.zip`** depuis la [dernière version](../../releases/latest).
2. Dans le back-office PrestaShop, ouvrez **Modules → Gestionnaire de modules**, cliquez sur **Installer un module** et déposez le fichier.
3. Cliquez sur **Configurer**.

> N'utilisez pas le bouton « Code → Download ZIP » de GitHub : son archive porte le nom de la branche, et PrestaShop refuse un module dont le dossier ne s'appelle pas `comnpay`.

## Configuration

Dans **Modules → ComNpay → Configurer** :

1. **Homologation** : saisissez votre numéro de TPE et votre clé secrète de test, puis enregistrez. Le paiement apparaît alors à l'étape de paiement de votre boutique.
2. Faites un paiement d'essai avec une [carte de test ComNpay](https://docs.comnpay.com/psp.html).
3. **Production** : saisissez votre numéro de TPE et votre clé secrète réels.
4. **Général** : passez « Environnement actif » sur **Production**.

Tant que le numéro de TPE et la clé de l'environnement actif ne sont pas renseignés, le module ne propose aucun paiement à vos clients.

### Tâche planifiée (recommandée)

La page de configuration affiche une **URL de rattrapage**. Faites-la appeler toutes les 5 à 15 minutes par une tâche planifiée de votre hébergement :

```
*/10 * * * * curl -s "https://votre-boutique.example/module/comnpay/cron?token=…" > /dev/null
```

Elle vérifie auprès de ComNpay les paiements restés sans notification et relit les échéances des paiements en 3 fois. Sans elle, ces vérifications ne se font qu'au retour du client sur la boutique, ou à la main.

## Utilisation

Le menu **Paiement** du back-office reçoit trois écrans.

| Écran | Usage |
|---|---|
| Tableau de bord ComNpay | vue d'ensemble, par période, environnement et devise |
| Transactions ComNpay | toutes les tentatives de paiement, export CSV, vérification auprès de ComNpay |
| Journaux ComNpay | le détail de chaque échange |

La fiche de chaque commande payée par ComNpay porte un encart **ComNpay** : état du paiement, remboursement, encaissement d'une pré-autorisation, échéancier du paiement en 3 fois.

Le numéro de transaction affiché par le module est celui du back-office ComNpay (« Transaction number »), ce qui permet de passer de l'un à l'autre.

### Pré-autorisation

Réglage « Encaissement » sur **Pré-autorisation**. La carte est autorisée à la commande, qui prend l'état « Paiement autorisé, à encaisser ». Vous encaissez tout ou partie du montant, ou annulez, depuis la fiche commande. Le client est prévenu par e-mail que sa carte sera débitée à l'expédition.

### Paiement en 3 fois

À activer dans la configuration, et sur votre contrat ComNpay. Il est proposé comme moyen de paiement distinct, dans la fourchette de panier que vous fixez ; ComNpay le refuse en dessous de 50 €.

À la commande, seule la première échéance est débitée. La commande est créée pour son montant total, à l'état « Payé en 3 fois, échéances en cours », et passe à l'état payé avec la dernière échéance. Une échéance refusée par la banque vous est signalée par e-mail.

### Remboursement

Depuis l'encart ComNpay de la fiche commande. Le motif est obligatoire et conservé. Vous pouvez limiter cette action à certains profils d'employés et fixer un plafond par opération.

- Plusieurs remboursements partiels sont possibles, dans la limite du montant payé.
- Pour un paiement en 3 fois, seules les échéances déjà débitées sont remboursables, et un remboursement n'annule pas les échéances à venir.
- Le réglage « Rembourser via ComNpay lors d'un remboursement PrestaShop » recrédite automatiquement le client quand vous créez un avoir.

## Mise à jour

Installez la nouvelle archive `comnpay.zip` par-dessus l'ancienne, de la même façon qu'à l'installation. Vos réglages, vos transactions et vos journaux sont conservés.

## Désinstallation

La désinstallation retire le module et ses écrans. Elle conserve volontairement l'historique des transactions et les réglages : une réinstallation les retrouve.

## Bon à savoir

- **La clé secrète** est enregistrée dans la configuration de PrestaShop. Elle n'est jamais renvoyée au navigateur ni écrite dans les journaux.
- **La notification de ComNpay** doit pouvoir joindre votre boutique. Si ce n'est pas le cas (boutique en local, pare-feu), le rattrapage prend le relais.
- **Le réglage « Simuler la notification »** sert aux développeurs, en homologation uniquement. Ne l'activez jamais sur une boutique ouverte au public.
- **Non pris en charge** : paiement en un clic, abonnement.
- **Jamais essayé** : multiboutique, plusieurs devises, PrestaShop 9.

## Développement

Les branches `main` et `develop` ne contiennent que le module. Le développement se fait dans la branche [`outillage`](../../tree/outillage), qui porte le module accompagné de son environnement Docker, de ses tests et de leur documentation : voir [CONTRIBUTING.md](../../blob/outillage/CONTRIBUTING.md).
