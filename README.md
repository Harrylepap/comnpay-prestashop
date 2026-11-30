# Outillage du module ComNpay pour PrestaShop

Cette branche ne contient pas le module. Elle porte ce qui sert à le développer : un environnement Docker, la suite de tests, la documentation de développement et l'intégration continue.

Le module est sur les branches [`main`](../../tree/main) (ce qui est livré) et [`develop`](../../tree/develop).

## Démarrer

```sh
git clone https://github.com/Harrylepap/comnpay-prestashop.git
cd comnpay-prestashop
git switch develop
git worktree add outillage outillage
cd outillage
docker compose up -d
```

La suite est dans [docs/DEVELOPPEMENT.md](docs/DEVELOPPEMENT.md) et [CONTRIBUTING.md](CONTRIBUTING.md).

| Fichier | Rôle |
|---|---|
| `docker-compose.yml` | boutique PrestaShop, base de données et boîte de réception de développement |
| `tests/` | tests automatisés, montés dans le module au démarrage |
| `docs/DEVELOPPEMENT.md` | fonctionnement interne et état des vérifications |
| `CONTRIBUTING.md` | branches, commits, livraison d'une version |
| `publier.sh` | construit `comnpay.zip` et publie une version |
| `.github/workflows/ci.yml` | intégration continue |
