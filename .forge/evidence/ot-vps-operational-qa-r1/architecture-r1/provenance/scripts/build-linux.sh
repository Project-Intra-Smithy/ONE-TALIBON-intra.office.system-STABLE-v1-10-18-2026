set -eu
umask 077
root=/root/one-talibon-operations-r1
src=$root/source
expected=51b9b948c8d0df6ab24513bdc80883de673f1199
if [ ! -d "$src/.git" ]; then
    GIT_TERMINAL_PROMPT=0 git clone --filter=blob:none --no-checkout --single-branch --branch candidate/ot-vps-default-compat-r1 --depth 32 https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026.git "$src"
fi
git -C "$src" fetch --depth 32 origin candidate/ot-vps-default-compat-r1
git -C "$src" checkout --detach "$expected"
test "$(git -C "$src" rev-parse HEAD)" = "$expected"
test -z "$(git -C "$src" status --porcelain --untracked-files=no)"
git -C "$src" merge-base --is-ancestor 34116e7ed8321c14c2a48b3542d68ce3ebddd7b8 HEAD
docker pull composer:2
docker pull node:22-bookworm-slim
composer=$(docker image inspect --format '{{index .RepoDigests 0}}' composer:2)
node=$(docker image inspect --format '{{index .RepoDigests 0}}' node:22-bookworm-slim)
docker run --rm --network none --entrypoint cat "$composer" /usr/bin/composer > "$root/composer.phar"
phpimage=sha256:c3b1a3ea74f104ee7cb83d287fbf82773898fa0b65ed4946a92dd72ca3b9b062
docker run --rm --name one-talibon-locked-php-build --memory 2g --pids-limit 128 --user 0 -v "$src:/src" -v "$root/composer.phar:/composer.phar:ro" -w /src --entrypoint php "$phpimage" /composer.phar install --no-dev --no-interaction --prefer-dist --no-progress --optimize-autoloader
docker run --rm --name one-talibon-locked-assets-build --memory 2g --pids-limit 128 --user 0 -v "$src:/src" -w /src "$node" sh -c 'npm ci --no-audit --no-fund && npm run build'
test -z "$(git -C "$src" status --porcelain --untracked-files=no)"
python3 "$src/scripts/deployment/build-package.py" --output "$root/linux-package-$expected" > "$root/linux-build-receipt.json"
printf '%s\n%s\n%s\n' "$composer" "$node" "$phpimage" > "$root/build-image-pins.txt"
cat "$root/linux-build-receipt.json"
