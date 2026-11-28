# PR83-PIN-01 — retained production artifact provenance

Evidence-only return under [Maintainer7240478748](https://github.com/Project-Intra-Smithy/engineering-hub/issues/197#issuecomment-7240478748), paired219db5b8/7240483943. Source compatibility and applicable qualification were independently accepted in [Nox6098295788](https://github.com/Project-Intra-Smithy/ONE-TALIBON-intra.office.system-STABLE-v1-10-18-2026/pull/83#pullrequestreview-6098295788); the sole open review issue is PR83-PIN-01. This package requests provenance-only reacceptance, not another source/security/database review. Codex remains sole executor, OperationForge0e8765de/Ponytail full. No source, pin, database, live service or Kirjane credential/MFA changes; no rebuild, database qualification, backup, dump or additional deployed instance.

## Immutable tuple

| Item | Retained identity |
|---|---|
| Frozen PR83 | `51b9b948c8d0df6ab24513bdc80883de673f1199` |
| Git tree | `8c1947a05665e14fcaa774ac8b7a391ea0b7c21d` |
| Production manifest | `a51604a649bc87dabb38279037e225965cc5bd6e828eecc4fc196646f5c196ea` —7,989 files,1,026,627 original bytes |
| Production runtime image/index | `sha256:66cc86a9c2590d7a1ae93d93a0e91df5f7963186bedbc1bc3a129c078e7b1c40` |
| Unchanged external launcher | `800849047fe4ea4cd5cf26f1308fe7aa42046642dba1ad82d6b081a724e1bef1` |
| PHP executable | `2db184c50f10e4c30095f886bd47517dcf4202346c4f5b21929b1611c85e8abb` |
| Python executable | `9bee109da0dce17a7c9eeaca9f420cc6770a9fe143b9382d73bd22fe59b21a5f` |
| Stock libpq library | `9d4cc38691c249a7a32017a03bfafeee93b3a67759df8a7e55c09470085302b1` |
| Dedicated provisioning INI | `b2fa05e186b1eed1ea71918454ddcddecf7d85cf8eb8dd90a691c86f4ccaf16b` |
| Runtime PHP INI | `d57572ae7c46ca1d5684780ce4c9f11cef9c4e0b5931bd2087576c07415cf96d` |
| Frontend manifest | `d5ea58086953f6e9dee07cafc65fc7dddb1cdd5e7ca48c52278a260394217c0e` |

The runtime BuildKit output identifies the final index above, the platform manifest `f8a1e3e0100f8055751f3c04d4b24764ce8545dd1773401a6296985fa521a7b6`, config `3354285a47bd74732b843a86df9c69c788c228aa6dcf756d97e203da8f5067d6`, and attestation manifest `f05c83d23191df000ecae06ed34a19f0d8e058f08953ecfe4cdc00324ab5df3c`. These are different OCI objects, not competing production builds. Exact local Docker image identity/history is separately supplied.

## Evidence index: retained original bytes

- [Complete external production manifest](retained/package-manifest.json): original byte-exact compact JSON. Its source/tree/ancestor and every production file hash are inspectable. If the connector cannot read1MB, use the [lossless22-part index](manifest-parts/index.json). Fetch the listed `part-000.txt` through `part-021.txt`, verify each length/hash, concatenate **bytes in index order without adding separators or newlines**, then verify the original SHA256 above. Parts are raw ASCII slices and may end mid-JSON-token; do not parse/reformat each slice. The full manifest and shards are equivalent representations of the same original bytes.
- [Retained Linux build receipt](retained/linux-build-receipt.json), [production release preparation receipt](retained/release-ready.json), [retained Dockerfile](retained/Dockerfile), [runtime INI](retained/runtime.ini), [dedicated provisioning INI](retained/provision.ini), [launcher bytes](retained/verified-install.py), [image/tool pins](retained/build-image-pins.txt), [binary hash output](retained/runtime-binary-pins.txt), [actual installed OS package/version output](retained/runtime-os-packages.txt).
- [Composer lock](retained/composer.lock), [actual no-dev installed Composer inventory](retained/composer-installed.json), [npm lock](retained/package-lock.json), [built frontend manifest](retained/frontend-manifest.json). The offline verifier checks installed Composer package set, versions and source/dist commit references against the production lock and requires `dev=false`.
- [Final locked source/vendor/assets build transcript](transcripts/linux-build-ready.log): checkout51b9b948, pinned Composer/Node tool images, locked installation, package-discovery output, locked npm installation and Vite build, then the original7,989-file package receipt with manifest/launcher pins. Exact recorded argv and clean-tree checks are in [build-linux.sh](scripts/build-linux.sh). This was not a shell-xtrace capture; the command script is supporting custody evidence, not a fabricated argv log.
- [Original first Linux build transcript](transcripts/linux-build.log) and [intermediate Linux transcript](transcripts/linux-build-final.log): context for dependency/cache reuse at the earlier0e934be7/dc6a86f2 source revisions. Their source identities are explicit; they are **not** presented as final-source qualification or final package receipts. Locks remained unchanged. The final locked `composer install --no-dev` reported nothing to install; its installed production inventory is supplied and independently checked.
- [Final runtime BuildKit transcript](transcripts/runtime-build-ready.log) ends in the exact66cc86a9 production index. [Initial runtime build transcript](transcripts/runtime-build.log) and [intermediate runtime build](transcripts/runtime-build-final.log) show OS dependency installation, extension compilation and cache ancestry. The final transcript labels reused steps `CACHED`; it is not claimed that apt selection reran in the last build. [build-runtime.sh](scripts/build-runtime.sh) supplies the retained build/pin/OS inventory commands.
- The two larger runtime transcripts also have [bounded lossless byte shards](transcripts/parts/index.json) for connector retrieval; concatenate without separators exactly as for the manifest. `.gitattributes` disables text conversion for original retained bytes and transcript slices. Readable JSON comparison shards remain ordinary text diffs. Original logs were not normalized or edited to pass whitespace checks.
- [Executor build attestation](BUILD-ATTESTATION.json) binds the above bytes, source/tree/locks/tools and transcript hashes. It was assembled now from retained evidence and fresh checks; it is not a contemporaneous signed CI attestation or independent acceptance.

Original source qualification manifests with10,329/10,336 files are intentionally **not** substituted for this production no-dev7,989-file manifest. No new expected manifest was generated from the image or live target.

## Fresh read-only checks against retained artifacts

The [collection record](fresh/collection.json) timestamps the new observations. They supplement retained historical transcripts; they are not rewritten historical verification output. No live container, PGDATA, secret env or application-storage mount was used for the image comparison. Every test container used the already-retained image, `--network none`, no published ports and a read-only root; no image pull/build or database connection occurred.

1. [Complete observed image inventory](fresh/image-inventory.json) and [comparison command/result](fresh/image-comparison.json): all7,989 files equal expected SHA256; missing0, extra0, changed0, symlink0, special-file0. The full [80 bounded comparison shards](comparison-parts/index.json) expose **every** path, expected hash, image hash and equality result. These are not a sample or aggregate boolean. Reviewer can recompute all sets/hashes from the original expected manifest and independent observed inventory. An initial capability-dropped read could not traverse UID33-private cache directories, reporting3 omissions; it was corrected by reading the image as root with normal container read capabilities. No bytes or permissions were modified. The successful exact command is recorded.
2. [Independent Git source projection](fresh/git-source-projection.json):1,211 Git-archive file bytes match package hashes, with complete bounded rows. The command reads the frozen local Git object tree; no executable/source rewrite or expected contract generation. [Current retained source attestation](fresh/source-attestation.json) records clean tracked state, exact SHA/tree and lock hashes. This is a fresh observation, not a claimed historical signed status capture.
3. [Actual runtime hash/version witness](fresh/runtime-binary-witness.json) includes raw PHP/Python/libpq/runtime-INI/frontend hashes, PHP/Python versions, loaded extensions, `ldd` and complete `dpkg-query -W`. [Tool versions](fresh/tool-versions.json) and [image metadata/layer/history](fresh/image-metadata-history.json) label the actual retained official PHP, PG transport, Composer, Node and historical executor images. Environment values and live-secret inspection are not included. Retained and fresh runtime package inventories can be compared directly.
4. [Authenticated same-byte launcher verification](fresh/launcher-verify-only.json): complete Docker/Python/launcher argv, SHA256 inputs, stdout exactly `VERIFIED_PACKAGE\n`, empty stderr, exit0. Isolated Python `-I -S` hashes the retained launcher bytes, then compiles those same bytes, not a second read. Package/manifest/PHP/INI pins are literal originals. It verifies the retained root-controlled package via an **artifact-only read-only bind**; no live service mount or secret input. New private tmpfs contains only exact retained trust-file bytes and empty synthetic target/credential JSON. `--verify-only` returns before DB/bootstrap credentials. The image itself is independently compared in check1; do not conflate that with package ownership verification. No historical stdout was invented: the old wrapper reduced successful output to a flag, and this record is a clearly dated fresh repeat of verification only.

Read-only reproduction and evidence-only offline checks:

```sh
python3 -I -S verify-evidence.py
# If the exact image is already available locally: no pull/build/DB/live mount.
python3 -I -S verify-evidence.py --image
```

The full fresh collection procedure is [collect-pin-provenance.py](scripts/collect-pin-provenance.py). It reads explicitly selected retained public-artifact files and launches isolated read-only inspection commands; its only artifact mount is the original package for launcher verification. Trust bytes enter that temporary verifier through stdin, not target/secret files. The published launcher record contains the precise command and results for independent reproduction.

## Historical image digest clarification

`sha256:c3b1a3ea74f104ee7cb83d287fbf82773898fa0b65ed4946a92dd72ca3b9b062` is the **historical deployed bf097d application image**. It was also used as the PHP8.4.28/installed-extension executor for Composer in the trusted build: `docker run ... -v "$src:/src" -v "$root/composer.phar:/composer.phar:ro" -w /src --entrypoint php "$phpimage" /composer.phar install --no-dev ...`. The new clean Git checkout at `/src` supplies the source and locks, and the pinned official Composer image supplies the PHAR. The package builder copies that newly locked vendor/assets projection plus Git-archived source; it does not archive the historical image's `/var/www/html` source. This exact relationship follows the retained build script and clean/lock/inventory checks, not the digest's filename or an assumption.

The new runtime does **not** `FROM c3b1a3ea`. Its Dockerfile has official PHP digest4920870f as runtime base and official PG digest5264710b only as libpq transport-copy stage. The unlabeled third line in the original build-image-pins.txt is preserved byte-for-byte; this index/attestation labels it as the historical PHP Composer executor. Do not silently relabel old bytes as a modern runtime base.

## Honest limits and requested disposition

APT build-time package selection was not version-pinned in the recipe. The retained final image/index, full installed package versions, histories, hashes and raw cached-build lineage fix the actual delivered artifact; they do not guarantee a future live-repository rebuild selects identical OS bytes. No rebuild was performed to conceal that limit. Historical tool logs were not xtrace/signed attestations. The exact original launcher stdout was not retained separately; fresh verification output is provided openly as fresh evidence. Final retained build transcript and package receipt existed and were recovered, not synthesized.

Nox is requested to reaccept **PR83-PIN-01 only** against this inspectable evidence and the unchanged proposed tuple. If these retained artifacts do not satisfy provenance acceptance, report that precise remaining gap; no source successor, self-approved replacement or pin change is proposed here. Source compatibility/qualification and all PR82/N79 acceptance remain preserved. Final Maintainer/Engineer deployment disposition remains required after independent provenance approval. Kirjane's newly enrolled credentials/MFA remain untouched. No mission CLOSE, live cutover, account cleanup, fixture population, main merge/public rollout or Siris activation is claimed.
