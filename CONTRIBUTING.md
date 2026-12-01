# Contribuer

## Les branches

| Branche | Contenu | Rôle |
|---|---|---|
| `outillage` | le module et son outillage (Docker, tests, documentation) | branche de travail : toute modification en part et y revient |
| `develop` | le module seul | intégration ; chaque fusion y produit une release candidate |
| `main` | le module seul | ce qui est livré ; chaque fusion y publie une version |

`develop` et `main` portent aussi un dossier `.github/`, qui contient leurs automatismes et rien d'autre. Il n'entre pas dans l'archive distribuée.

## Le parcours d'une modification

```
feature/xxx ──▶ outillage ──▶ develop ──▶ main
   (toi)      (module + tests)  (module)   (module)
                    │              │          │
                    │              │          ├─ version vX.Y.Z publiée
                    │              │          └─ module reporté dans outillage si besoin
                    │              └─ release candidate vX.Y.Z-rc.N
                    └─ le module est extrait et proposé à develop
```

1. **Créer une branche `feature/<sujet>` depuis `outillage`.** Le code et les tests qui le vérifient se modifient ensemble, dans les mêmes commits.
2. **Ouvrir une demande de fusion vers `outillage`.** GitHub vérifie la syntaxe sous PHP 8.1 à 8.4, lance la suite de tests dans une boutique PrestaShop 8 puis dans une boutique PrestaShop 9, et contrôle le contenu de l'archive.
3. **À la fusion, le module est extrait.** Le flux « Module vers develop » copie le module, sans l'outillage, sur la branche `module/depuis-outillage`. Son résumé donne le lien pour **ouvrir la demande de fusion vers `develop`**. Les mêmes vérifications s'y appliquent.
4. **À la fusion dans `develop`, une release candidate est publiée** : la pré-version `vX.Y.Z-rc.N`, avec son `comnpay.zip`. C'est ce fichier que l'on installe sur une boutique de test pour valider.
5. **Une fois la candidate validée, ouvrir une demande de fusion de `develop` vers `main`.** GitHub vérifie en plus que le numéro de version est neuf et supérieur au précédent, sauf si seule la documentation a changé.
6. **À la fusion dans `main`, la version est publiée** : l'étiquette `vX.Y.Z` est lue dans `comnpay.php`, l'archive est construite et jointe à une version GitHub.

Les demandes de fusion vers `develop` et `main` sont toujours ouvertes et fusionnées par une personne. Les automatismes préparent les branches et publient ; ils ne décident pas de ce qui est livré.

`develop` et `main` sont protégées, administrateurs compris : aucune poussée directe, et sept vérifications doivent être vertes. L'une d'elles, « Module seul », refuse toute branche qui contiendrait de l'outillage. Fusionner `outillage` directement dans `develop` est donc impossible : le module passe par `module/depuis-outillage`.

`outillage` n'exige pas de demande de fusion, pour que le flux « Module vers outillage » puisse y écrire. Une poussée directe y reste donc possible. C'est `develop` qui tient lieu de filet.

### Le numéro de version

Il n'est écrit qu'à un endroit : `$this->version` dans `comnpay.php`. Les étiquettes en découlent.

La première modification de code d'un cycle l'augmente. Tant que `develop` porte un numéro déjà publié, aucune release candidate n'est produite ; la vérification le signale. Si le schéma de la base ou les réglages changent, ajouter `upgrade/upgrade-X.Y.Z.php`.

**Seul un changement de code ouvre un nouveau numéro.** Une modification qui ne touche qu'à la documentation (les fichiers `.md`, dont le README) garde le numéro en place. Elle suit le même parcours jusqu'à `main`, mais ne produit ni release candidate ni version : l'archive distribuée reste celle de la dernière version. Dès qu'un autre fichier a changé depuis la version publiée, la demande de fusion vers `main` est refusée tant que le numéro n'est pas augmenté.

### Correction urgente

Une branche `hotfix/<sujet>` part de `main` et y revient par une demande de fusion, avec un numéro de version augmenté. La version est publiée comme les autres.

Le flux « Module vers outillage » reporte alors le correctif dans `outillage`, sans intervention : elle doit toujours porter le dernier module. Il ne reporte que ce que la fusion a changé, pour ne pas défaire les fonctionnalités en cours. Si le correctif touche une ligne qu'`outillage` a déjà modifiée, il échoue et donne la commande à lancer à la main.

Reste à reporter le correctif de `main` vers `develop` par une demande de fusion ; le résumé de la publication en donne le lien.

## Ce qui est de l'outillage

Tout ce que `.gitattributes` marque `export-ignore` : `.github/`, `tests/`, `docs/`, `docker-compose.yml`, `.env.example`, `CONTRIBUTING.md`. Le reste est le module. Un nouveau fichier d'outillage doit être ajouté à cette liste **et** à celle du flux `.github/workflows/module.yml` ; la vérification refuse une archive qui en contiendrait.

Les automatismes de `develop` et `main` ne viennent pas d'`outillage`. Ils se modifient par une demande de fusion ordinaire, depuis une branche tirée de `develop`.

## Messages de commit

Format [Conventional Commits](https://www.conventionalcommits.org/fr/), en français.

```
type(domaine): ce que le commit change, à l'infinitif

Pourquoi ce changement, ce qu'il règle, ce qu'il laisse de côté.
```

Types utilisés : `feat`, `fix`, `test`, `docs`, `refactor`, `chore`, `ci`.

Le corps explique la raison, pas le détail du code : le diff montre déjà le comment. Quand un comportement de ComNpay a été constaté par un essai, le commit le dit, avec la date.

Le titre d'une demande de fusion suit le même format : c'est lui qui sert de message au module extrait vers `develop`.

## Avant de pousser

```sh
docker compose exec -u www-data prestashop php modules/comnpay/tests/run.php --with-orders
```

## Ajouter un texte ou une langue

Les textes de l'interface s'écrivent en anglais dans le code (`$this->l('…')` en PHP, `{l s='…' mod='comnpay'}` dans les gabarits). Leur traduction française va dans `translations/fr.php`. Les tests refusent un texte source en français ou sans traduction.
