# Guide: file storage (local disk or S3)

Everything the application stores (report PDFs, imaging, analyzer pictures, signatures, finance receipts, logos, QC files) goes through one attachment service. Where the bytes live is a `.env` choice, no code change.

| Disk name | Holds | Local folder (default) | S3 key prefix |
|---|---|---|---|
| `phi` | report PDFs, imaging, result files, patient documents, signatures, receipts (encrypted at rest by the app for most kinds) | `storage/app/phi` | `phi/` |
| `private` | QC files, exports | `storage/app/private-files` | `private/` |
| `public_assets` | logo, letterhead images | `storage/app/public` | `public/` |

An attachment row keeps its disk name, its path (`{company}/{branch}/{kind}/{uuid}.{ext}`), size, MIME and SHA-256. No public URL is stored; downloads are short-lived signed links checked against tenant and permission first.

## Option 1: local (default)

```dotenv
FILESYSTEM_DISK=local
```

Back up `storage/app` with the database (see [../deploy.md](../deploy.md) section 4).

## Option 2: S3 or an S3-compatible store

Create a **private** bucket first (block public access). Then:

```dotenv
FILESYSTEM_DISK=s3
AWS_ACCESS_KEY_ID=<access key>
AWS_SECRET_ACCESS_KEY=<secret key>
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=<bucket name>
AWS_ROOT_PREFIX=pathlab-prod          # optional: one bucket can serve several installs
AWS_SSE=AES256                         # optional: AES256 or aws:kms (then AWS_SSE_KMS_KEY_ID=<key id>)
# MinIO, Cloudflare R2, Wasabi, DigitalOcean Spaces:
# AWS_ENDPOINT=https://<endpoint>
# AWS_USE_PATH_STYLE_ENDPOINT=true
```

Keep PHI local but put public assets on S3 (or the reverse) with per-disk overrides: `LAB_PHI_DISK_DRIVER`, `LAB_PRIVATE_DISK_DRIVER`, `LAB_PUBLIC_ASSETS_DISK_DRIVER` (each `local` or `s3`).

If the browser must reach the bucket (direct image upload and thumbnails), allow your S3 / CDN host in the Content-Security-Policy: `LAB_CSP_CONNECT_SRC` and `LAB_CSP_IMG_SRC` (space separated), and set a CORS rule on the bucket for `PUT` from `APP_URL`.

Then:

```bash
php artisan config:clear
php artisan queue:restart
```

Large imaging files upload straight from the browser to S3 with presigned URLs (`LAB_UPLOAD_PRESIGN_MINUTES=15`, downloads `LAB_DOWNLOAD_URL_MINUTES=10`); the server then records size, MIME and checksum. Files the server encrypts itself (most PHI kinds) go through the server instead.

## Moving existing files (read before switching a live install)

Switching `FILESYSTEM_DISK` changes the driver behind the same disk names (`phi`, `private`, `public_assets`). Existing rows still say `phi` etc., so after the switch they point at the empty bucket. Copy the files first, keeping the relative path:

```bash
# example with the AWS CLI; rclone works the same. Run BEFORE switching .env, on a copy first.
aws s3 sync storage/app/phi           s3://<bucket>/<AWS_ROOT_PREFIX>/phi/
aws s3 sync storage/app/private-files s3://<bucket>/<AWS_ROOT_PREFIX>/private/
aws s3 sync storage/app/public        s3://<bucket>/<AWS_ROOT_PREFIX>/public/
```

Bytes are copied as stored: encrypted files stay encrypted with the same `APP_KEY`, so keep `APP_KEY` safe.

`php artisan lab:storage:migrate <from> <to> [--dry-run] [--delete-source]` copies attachment files between two disks that are both defined in `config/filesystems.php` and repoints the rows whose `disk` equals `<from>`. It only helps when rows reference a different disk name than the one you move to; it does not cover the plain `FILESYSTEM_DISK=local` to `s3` switch described above. Always run it with `--dry-run` first. This procedure has not been exercised against a real bucket by the maintainers: test on a staging copy.

## Checks and backups

- With S3, turn on bucket versioning instead of file backups; keep a copy of `.env` (above all `APP_KEY`) outside git.
- An optional integration test against a real bucket is skipped unless `LAB_S3_TEST_BUCKET` (and the related `LAB_S3_TEST_*` keys) are set; the default test suite never calls S3.
- Orphaned direct-upload reservations are pruned daily by the scheduler (`lab:storage:prune-pending`).
