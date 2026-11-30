# Contribuer

## Branches

Le dépôt suit un flux à deux branches permanentes.

| Branche | Rôle |
|---|---|
| `main` | ce qui est livré ; chaque fusion y est étiquetée `vX.Y.Z` |
| `develop` | intégration ; point de départ de tout travail |
| `feature/<sujet>` | une fonctionnalité ou un correctif, tirée de `develop` |
| `release/<version>` | préparation d'une livraison, tirée de `develop` |
| `hotfix/<sujet>` | correction urgente, tirée de `main` |

Le chemin normal est `feature/…` → `develop` → `release/…` → `main`. Les fusions se font sans avance rapide (`--no-ff`), pour que chaque fonctionnalité reste lisible dans l'historique. Un `hotfix` est fusionné dans `main` puis reporté dans `develop`.

## Messages de commit

Format [Conventional Commits](https://www.conventionalcommits.org/fr/), en français.

```
type(domaine): ce que le commit change, à l'infinitif

Pourquoi ce changement, ce qu'il règle, ce qu'il laisse de côté.
```

Types utilisés : `feat`, `fix`, `test`, `docs`, `refactor`, `chore`, `ci`.

Le corps explique la raison, pas le détail du code : le diff montre déjà le comment. Quand un comportement de ComNpay a été constaté par un essai, le commit le dit, avec la date.

## Avant de pousser

```sh
docker compose exec -u www-data prestashop php modules/comnpay/tests/run.php --with-orders
```

L'intégration continue rejoue ces tests dans une boutique neuve et vérifie la syntaxe sous PHP 8.1, 8.2 et 8.3.

## Livrer une version

1. Sur une branche `release/X.Y.Z` tirée de `develop` : mettre à jour `$this->version` dans `comnpay.php` et, si le schéma ou les réglages changent, ajouter `upgrade/upgrade-X.Y.Z.php`.
2. Fusionner la branche dans `main`, puis reporter `main` dans `develop`.
3. Étiqueter `main` : `git tag -a vX.Y.Z -m "Version X.Y.Z"` puis `git push --follow-tags`.

L'étiquette déclenche la construction de l'archive `comnpay.zip`, jointe à la version GitHub. C'est ce fichier que les utilisateurs téléchargent. Elle est refusée si elle ne correspond pas à la version déclarée dans le module.

## Ce qui est distribué

Le dépôt est le module : ses fichiers sont à la racine. L'outillage de développement (tests, Docker, intégration continue, `docs/`) vit dans le même dépôt mais porte l'attribut `export-ignore` dans `.gitattributes`, ce qui l'écarte de l'archive. Tout nouveau fichier d'outillage doit y être ajouté ; l'intégration continue refuse une archive qui en contiendrait.

## Ajouter un texte ou une langue

Les textes de l'interface s'écrivent en anglais dans le code (`$this->l('…')` en PHP, `{l s='…' mod='comnpay'}` dans les gabarits). Leur traduction française va dans `translations/fr.php`. Les tests refusent un texte source en français ou sans traduction.
