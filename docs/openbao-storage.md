# OpenBao: from file storage to raft

OpenBao 2.7.0 removed the `file` storage backend ([changelog](https://github.com/openbao/openbao/blob/main/CHANGELOG.md#270), "Remove `file` storage backend support"). The catalog's OpenBao used it on `openbao/openbao:latest`, so a new install stopped at start with `unknown storage type file`. The template now uses integrated storage (raft) with one node, on `openbao/openbao:2.7`. The data is in the same volume as before, in `/openbao/file/raft`.

## Apps you already deployed

A template change doesn't touch them. Each app keeps the files it was deployed with and its data stays in its volume. Its machine keeps the image it pulled, since a redeploy doesn't pull a newer one, so it only stops starting once it gets OpenBao 2.7.0 or later (on a machine that pulls the image again, for example). Its data is still there then, and the steps below bring it back.

To move one to raft, on its machine, with `<name>` the app's name:

1. Stop the app from its page.
2. Write a `migrate.hcl`:

    ```hcl
    storage_source "file" {
      path = "/openbao/file"
    }

    storage_destination "raft" {
      path    = "/openbao/file/raft"
      node_id = "openbao"
    }

    cluster_addr = "http://127.0.0.1:8201"
    ```

3. Copy the data into raft, in a one-off container on the app's volume:

    ```sh
    docker run --rm -v serveros-<name>_data:/openbao/file \
      -v "$PWD/migrate.hcl:/migrate.hcl:ro" \
      openbao/openbao:2.7 operator migrate -config=/migrate.hcl
    ```

    It ends with "Success! All of the keys have been migrated." The file data stays next to it, unchanged.

4. Deploy OpenBao from the catalog again with the same name and domain. That replaces its files with the raft ones and keeps its volume.
5. Unseal it with the same unseal keys. The root token, mounts and secrets are as before.

Use the 2.7 image for step 3: OpenBao 2.8.0 also takes `file` out of `bao operator migrate`. Keep the node ID and cluster address in `migrate.hcl` as they are, since raft records them and the template's config uses the same ones.

If it was deployed again before step 3, OpenBao comes up new and not initialised. Don't initialise it: stop it and carry on from step 3. The [`bao operator migrate` docs](https://openbao.org/docs/commands/operator/migrate/) have the rest.
