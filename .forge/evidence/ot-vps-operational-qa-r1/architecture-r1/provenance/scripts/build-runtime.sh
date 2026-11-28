set -eu
root=/root/one-talibon-operations-r1
build=$root/linux-package-51b9b948c8d0df6ab24513bdc80883de673f1199
test -d "$build/package"
cp "$root/Runtime.Dockerfile" "$build/Dockerfile"
cp "$root/runtime.ini" "$build/runtime.ini"
docker build --pull=false -t one-talibon-runtime:51b9b948c8d0 -f "$build/Dockerfile" "$build"
docker image inspect --format '{{.Id}}' one-talibon-runtime:51b9b948c8d0 > "$root/runtime-image-pin.txt"
docker run --rm --network none --read-only --tmpfs /tmp --entrypoint php one-talibon-runtime:51b9b948c8d0 -r 'echo json_encode(["php"=>PHP_VERSION,"pdo_pgsql"=>extension_loaded("pdo_pgsql"),"runtime_uid"=>posix_geteuid()]);'
printf '\n'
docker run --rm --network none --read-only --entrypoint sha256sum one-talibon-runtime:51b9b948c8d0 /usr/local/bin/php /usr/bin/python3.11 /usr/local/etc/php/conf.d/one-talibon-runtime.ini /usr/local/lib/libpq.so.5 > "$root/runtime-binary-pins.txt"
docker run --rm --network none --read-only --entrypoint dpkg-query one-talibon-runtime:51b9b948c8d0 -W > "$root/runtime-os-packages.txt"
