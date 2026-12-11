#!/usr/bin/env bash
set -Eeuo pipefail
HERE=$(cd -- "$(dirname -- "$0")/.." && pwd -P)
WORK=$(mktemp -d)
trap 'rm -rf -- "$WORK"' EXIT
cat > "$WORK/allowed" <<'FILES'
app/Services/Crm/DossierMailDelivery.php
bootstrap/app.php
resources/js/dossier-mail-status.js
routes/crm.php
database/migrations/2026_10_28_200000_create_appointment_mail_deliveries_table.php
database/migrations/2026_10_29_150000_add_portal_notification_preferences_to_users.php
database/migrations/2026_11_05_130000_add_organisation_report_download_naming.php
database/migrations/2026_11_06_120000_create_lot_report_exports_table.php
database/migrations/2026_11_09_200000_create_technician_incidents_table.php
database/migrations/2026_11_10_120000_add_mymar_technician_incidents.php
database/migrations/2026_11_27_100000_create_lot_appointment_activities_table.php
database/migrations/2026_12_01_090000_add_lot_client_tracking.php
database/migrations/2026_12_01_090100_add_global_plus_export_to_dossier_operations.php
database/migrations/2026_12_02_100000_add_global_plus_catalog_mappings.php
database/migrations/2026_12_02_130000_create_portal_dossier_processing_table.php
database/migrations/2026_12_02_170000_add_synthesis_to_lots.php
database/migrations/2026_12_03_100000_add_booking_confirmation_template_to_services.php
database/migrations/2026_12_08_100000_create_mymar_follow_up_notes_table.php
database/migrations/2026_12_08_100100_create_mymar_confirmation_deliveries_table.php
database/migrations/2026_12_09_130000_add_portal_lot_follow_up.php
config/report_exports.php
config/admin.php
config/calendar.php
vite.config.js
package.json
package-lock.json
database/seeders/CoffracServiceAliasSeeder.php
tools/deploy/update-production-release.sh
FILES
bash "$HERE/update-production-release.sh" --check-scope "$WORK/allowed"
identifier='[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+'
sed -n '/^for migration in /,/; do$/p' "$HERE/update-production-release.sh" |
    sed '1s/^for migration in //; $s/; do$//; s/\\$//' | tr '[:blank:]' '\n' |
    sed '/^$/d' > "$WORK/migration-tokens"
if grep -Ev "^$identifier$" "$WORK/migration-tokens"; then
    echo 'FAIL : argument inattendu dans la boucle des migrations.' >&2
    exit 1
fi
sort "$WORK/migration-tokens" > "$WORK/migrations"
sed -n '/^    \$allowed = /,/];$/p' "$HERE/update-production-release.php" | grep -Eo "$identifier" | sort > "$WORK/database-guard"
sed -n '/array_diff(\$pending,/p' "$HERE/templates/production-release-launcher.sh.in" | grep -Eo "$identifier" | sort > "$WORK/launcher-guard"
cmp "$WORK/migrations" "$WORK/database-guard"
cmp "$WORK/migrations" "$WORK/launcher-guard"
sed -E 's#^#database/migrations/#;s/$/.php/' "$WORK/migrations" > "$WORK/migration-paths"
bash "$HERE/update-production-release.sh" --check-scope "$WORK/migration-paths"
for file in bootstrap/providers.php config/database.php composer.json composer.lock node_modules/quill/quill.js database/seeders/UnapprovedSeeder.php database/migrations/2026_10_29_160000_unapproved.php public/unapproved.php .env; do
    printf '%s\n' "$file" > "$WORK/refused"
    if bash "$HERE/update-production-release.sh" --check-scope "$WORK/refused" > "$WORK/output" 2>&1; then
        echo 'FAIL : changement hors perimetre accepte.' >&2
        exit 1
    fi
done
printf 'OK : garde-fou commun, controle avant maintenance, chemins non approuves refuses.\n'
