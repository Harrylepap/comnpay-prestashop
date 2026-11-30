# Contribuer

## Branches

| Branche | Contenu | Rôle |
|---|---|---|
| `main` | le module, rien d'autre | ce qui est livré ; chaque fusion y est étiquetée `vX.Y.Z` |
| `develop` | le module, rien d'autre | intégration ; point de départ de tout travail sur le module |
| `feature/<sujet>` | le module | une fonctionnalité ou un correctif, tirée de `develop` |
| `release/<version>` | le module | préparation d'une livraison, tirée de `develop` |
| `hotfix/<sujet>` | le module | correction urgente, tirée de `main` |
| `outillage` | Docker, tests, documentation, intégration continue | indépendante : jamais fusionnée avec les précédentes |

Le chemin normal du module est `feature/…` → `develop` → `release/…` → `main`. Les fusions se font sans avance rapide (`--no-ff`), pour que chaque fonctionnalité reste lisible dans l'historique. Un `hotfix` est fusionné dans `main` puis reporté dans `develop`.

La branche `outillage` n'a aucun ancêtre commun avec les autres. Elle se déplie à côté du module avec `git worktree add outillage outillage` et se pousse directement. Un test qui accompagne une fonctionnalité se commite donc ici, séparément du code qu'il vérifie.

## Messages de commit

Format [Conventional Commits](https://www.conventionalcommits.org/fr/), en français.

```
type(domaine): ce que le commit change, à l'infinitif

Pourquoi ce changement, ce qu'il règle, ce qu'il laisse de côté.
```

Types utilisés : `feat`, `fix`, `test`, `docs`, `refactor`, `chore`, `ci`.

Le corps explique la raison, pas le détail du code : le diff montre déjà le comment. Quand un comportement de ComNpay a été constaté par un essai, le commit le dit, avec la date.

## Avant de pousser le module

Depuis le dossier `outillage/` :

```sh
docker compose exec -u www-data prestashop php modules/comnpay/tests/run.php --with-orders
```

## Livrer une version

1. Sur une branche `release/X.Y.Z` tirée de `develop` : mettre à jour `$this->version` dans `comnpay.php` et, si le schéma ou les réglages changent, ajouter `upgrade/upgrade-X.Y.Z.php`.
2. Fusionner la branche dans `main`, puis reporter `main` dans `develop`.
3. Étiqueter `main` : `git tag -a vX.Y.Z -m "Version X.Y.Z"` puis `git push --follow-tags`.
4. Depuis `outillage/` : `./publier.sh X.Y.Z`.

Le script construit `comnpay.zip` à partir de l'étiquette et le joint à une version GitHub. C'est ce fichier que les utilisateurs téléchargent. Il refuse une étiquette qui ne correspond pas à la version déclarée dans le module.

## Ajouter un texte ou une langue

Les textes de l'interface s'écrivent en anglais dans le code (`$this->l('…')` en PHP, `{l s='…' mod='comnpay'}` dans les gabarits). Leur traduction française va dans `translations/fr.php`. Les tests refusent un texte source en français ou sans traduction.
