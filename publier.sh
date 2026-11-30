#!/usr/bin/env bash
# Publie une version du module : construit comnpay.zip depuis l'étiquette vX.Y.Z et le joint
# à une version GitHub. À lancer depuis ce dossier, une fois l'étiquette poussée sur main.
#
#   ./publier.sh 0.7.2
#
# Les branches main et develop ne portent aucun flux GitHub : la publication se fait donc ici.
set -euo pipefail

version="${1:?Usage : ./publier.sh X.Y.Z}"
tag="v$version"
module="$(cd "$(dirname "$0")/.." && pwd)"
ici="$(cd "$(dirname "$0")" && pwd)"

git -C "$module" fetch --quiet --tags origin
if ! git -C "$module" rev-parse --quiet --verify "refs/tags/$tag" > /dev/null; then
    echo "L'étiquette $tag n'existe pas. La poser sur main et la pousser d'abord." >&2
    exit 1
fi

declared=$(git -C "$module" show "$tag:comnpay.php" | sed -n "s/.*\$this->version = '\([0-9.]*\)'.*/\1/p")
if [ "$declared" != "$version" ]; then
    echo "L'étiquette $tag ne correspond pas à la version $declared déclarée dans comnpay.php." >&2
    exit 1
fi

# Le dossier interne s'appelle comnpay, comme PrestaShop l'exige pour installer le module.
git -C "$module" archive --format=zip --prefix=comnpay/ -o "$ici/comnpay.zip" "$tag"

if git -C "$module" archive --format=tar --prefix=comnpay/ "$tag" | tar -t | grep -E '^comnpay/(tests|docs|outillage|\.github)/|^comnpay/docker-compose\.yml$' > /dev/null; then
    echo "L'archive contient de l'outillage de développement : publication annulée." >&2
    exit 1
fi

depot=$(git -C "$module" remote get-url origin | sed -E 's#(https://github.com/|git@github.com:)##; s#\.git$##')
gh release create "$tag" "$ici/comnpay.zip" --repo "$depot" --title "$tag" --generate-notes --verify-tag
echo "Version $tag publiée : https://github.com/$depot/releases/tag/$tag"
