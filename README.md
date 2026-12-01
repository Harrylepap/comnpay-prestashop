# ComNpay pour PrestaShop

Module de paiement par carte bancaire [ComNpay](https://www.comnpay.com) (Afone Paiement) pour PrestaShop 8 et 9.

Vos clients paient sur la page sécurisée de ComNpay ; vous suivez, encaissez et remboursez depuis votre back-office.

- Débit immédiat, pré-autorisation ou paiement en 3 fois.
- Remboursement total ou partiel depuis la fiche commande.
- Rattrapage automatique des paiements dont la notification n'arrive pas.
- Tableau de bord, alertes par e-mail, journal des échanges.
- Français et anglais.

## Installation

Prérequis : PrestaShop 8 ou 9, PHP 8.1 à 8.4, un contrat ComNpay. Paiements en euros uniquement.

1. Téléchargez **`comnpay.zip`** depuis la [dernière version](../../releases/latest).
2. Dans le back-office, ouvrez **Modules → Gestionnaire de modules → Installer un module** et déposez le fichier.
3. Cliquez sur **Configurer** et saisissez votre numéro de TPE et votre clé secrète.

N'utilisez pas le bouton « Code → Download ZIP » : PrestaShop refuse son archive.

## Documentation

Tout le reste est dans le **[wiki](../../wiki)** : configuration, modes de paiement, remboursement, suivi des paiements, tâche planifiée, e-mails, questions fréquentes.

Le développement se fait dans la branche [`outillage`](../../tree/outillage).

## Licence

Module libre et gratuit, publié sous [Academic Free License 3.0](LICENSE). Il est fourni sans garantie.

C'est un projet bénévole et indépendant, maintenu par Bako Harry Rakotondratompo. ComNpay est une marque d'Afone Paiement.
