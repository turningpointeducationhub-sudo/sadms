<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\DocumentSellerSnapshot;
use App\Support\CompanyLogo;
use App\Support\Gst;

/**
 * Company settings — the seller/distributor identity printed on tax invoices,
 * credit notes, purchase orders and challans.
 *
 * Reads and writes ONLY the calling tenant's own `tenants` row (no id in the
 * URL, so there is no cross-tenant surface). SUPER_ADMIN only, both verbs.
 *
 * Facts this class deliberately respects (verified against the code, not
 * assumed):
 *   - DocumentBuilder re-reads the tenants row on EVERY render; invoices and
 *     credit_notes hold no seller snapshot. Saving here therefore changes how
 *     already-issued documents REPRINT. Nothing here rewrites any stored
 *     document, and the response says so (`reprintsUseCurrentDetails`).
 *   - OrderService derives intra- vs inter-state GST from tenants.state_code
 *     for NEW orders. Changing the state is therefore a tax-affecting act and
 *     needs an explicit confirmation flag; existing orders keep the tax they
 *     were frozen with.
 *   - No legal detail is invented or defaulted: every optional field may stay
 *     empty, and `documentReadiness` reports what is still missing.
 */
final class CompanyController
{
    private const RULES = [
        'name' => 'required|string|max:160',
        'legalName' => 'nullable|string|max:200',
        'gstin' => 'nullable|string|max:15',
        'pan' => 'nullable|string|max:10',
        'stateCode' => 'required|string|max:2',
        'email' => 'nullable|email|max:191',
        'phone' => 'nullable|string|max:15',
        'addressLine1' => 'nullable|string|max:191',
        'addressLine2' => 'nullable|string|max:191',
        'city' => 'nullable|string|max:80',
        'pincode' => 'nullable|string|max:6',
        'logoUrl' => 'nullable|string|max:500',
    ];

    /** API field => tenants column. */
    private const COLUMNS = [
        'name' => 'name',
        'legalName' => 'legal_name',
        'gstin' => 'gstin',
        'pan' => 'pan',
        'stateCode' => 'state_code',
        'email' => 'email',
        'phone' => 'phone',
        'addressLine1' => 'address_line1',
        'addressLine2' => 'address_line2',
        'city' => 'city',
        'pincode' => 'pincode',
        'logoUrl' => 'logo_url',
    ];

    /** Fields a GST tax document is expected to carry for the seller. */
    private const DOCUMENT_FIELDS = ['legalName', 'gstin', 'addressLine1', 'city', 'pincode', 'stateCode'];

    /** GST state/UT codes: 01-38, 97 (other territory), 99 (centre jurisdiction). */
    private const STATE_CODE_PATTERN = '/^(0[1-9]|[12][0-9]|3[0-8]|97|99)$/';

    // One definition of "an uploader-produced logo path", shared with the PDF renderer.
    private const LOGO_PATTERN = CompanyLogo::PATTERN;

    public function show(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json($this->present($this->load(false)));
    }

    public function update(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $input = $request->all();
        $provided = array_intersect_key(self::RULES, $input);

        if ($provided === []) {
            throw HttpException::validation(['body' => ['Provide at least one company field to update.']]);
        }

        $data = $this->normalize(Validator::validate($input, $provided));
        $confirmedStateChange = ($input['confirmStateCodeChange'] ?? false) === true;
        $tenantId = Auth::tenantId();

        // Document history (2026-09-22, owner-authorized) — the self-verifying cutover gate. Refuses this
        // save while ANY issued invoice or credit note lacks its own frozen seller-details snapshot, so a
        // settings change can never retroactively alter what an already-issued document shows on reprint.
        // This is a LIVE count against real data (DocumentSellerSnapshot::gapCounts()'s own docblock explains
        // why), not a one-time flag — it stays correct even if the backfill is skipped, run out of order, or
        // a writer is deployed late. See docs/OPERATIONS.md and scripts/backfill_document_seller_snapshots.php.
        $gaps = DocumentSellerSnapshot::gapCounts($tenantId);
        if ($gaps['invoices'] > 0 || $gaps['creditNotes'] > 0) {
            throw HttpException::conflict(
                'Company settings cannot be saved yet: ' . $gaps['invoices'] . ' invoice(s) and '
                . $gaps['creditNotes'] . ' credit note(s) do not yet have a preserved seller-details snapshot. '
                . 'Run the one-time legacy-baseline backfill first so every already-issued document is protected '
                . 'before anything can change (scripts/backfill_document_seller_snapshots.php).'
            );
        }

        $changes = Database::transaction(function () use ($data, $confirmedStateChange, $tenantId): array {
            $existing = $this->load(true);
            $merged = $existing;
            foreach ($data as $field => $value) {
                $merged[self::COLUMNS[$field]] = $value;
            }

            $this->assertConsistent($merged, $data, $existing, $confirmedStateChange);

            $diff = [];
            $update = [];
            foreach ($data as $field => $value) {
                $column = self::COLUMNS[$field];
                if (($existing[$column] ?? null) !== $value) {
                    $diff[$field] = ['from' => $existing[$column] ?? null, 'to' => $value];
                    $update[$column] = $value;
                }
            }

            if ($update !== []) {
                Database::update('tenants', $update, 'id = :id', ['id' => $tenantId]);
            }

            return $diff;
        });

        if ($changes !== []) {
            Audit::record(
                'updated', 'company', $tenantId,
                'Company settings updated: ' . implode(', ', array_keys($changes)),
                ['changed' => $changes]
            );
        }

        Response::json($this->present($this->load(false)));
    }

    /** @return array<string,mixed> the caller's own tenants row */
    private function load(bool $forUpdate): array
    {
        $row = Database::selectOne(
            'SELECT * FROM tenants WHERE id = :id' . ($forUpdate ? ' FOR UPDATE' : ''),
            ['id' => Auth::tenantId()]
        );

        if ($row === null) {
            throw HttpException::notFound('Company');
        }

        return $row;
    }

    /**
     * Trim; empty optional text becomes NULL (never the string ''); GSTIN/PAN
     * upper-cased. `name` and `stateCode` may not be blanked.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function normalize(array $data): array
    {
        $out = [];
        foreach ($data as $field => $value) {
            $value = is_string($value) ? trim($value) : $value;
            if ($value === '') {
                if (in_array($field, ['name', 'stateCode'], true)) {
                    throw HttpException::validation([$field => ['This field cannot be empty.']]);
                }
                $value = null;
            }
            if (in_array($field, ['gstin', 'pan'], true) && is_string($value)) {
                $value = strtoupper($value);
            }
            $out[$field] = $value;
        }

        return $out;
    }

    /**
     * Cross-field and format rules, evaluated on the row AS IT WOULD BE saved.
     *
     * @param array<string,mixed> $merged
     * @param array<string,mixed> $data
     * @param array<string,mixed> $existing
     */
    private function assertConsistent(array $merged, array $data, array $existing, bool $confirmedStateChange): void
    {
        $errors = [];

        $state = (string) ($merged['state_code'] ?? '');
        if (!preg_match(self::STATE_CODE_PATTERN, $state)) {
            $errors['stateCode'] = ['State code must be a valid two-digit GST state code (01-38, 97 or 99).'];
        }

        $gstin = $merged['gstin'] ?? null;
        if ($gstin !== null) {
            if (!Gst::isValidGstin((string) $gstin)) {
                $errors['gstin'] = ['That GSTIN is not valid (format or check digit).'];
            } elseif (substr((string) $gstin, 0, 2) !== $state) {
                $errors['gstin'] = ['The first two digits of the GSTIN (' . substr((string) $gstin, 0, 2)
                    . ') must match the state code (' . $state . ').'];
            }
        }

        $pan = $merged['pan'] ?? null;
        if ($pan !== null) {
            if (!preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', (string) $pan)) {
                $errors['pan'] = ['That PAN is not valid (expected format AAAAA9999A).'];
            } elseif ($gstin !== null && !isset($errors['gstin']) && substr((string) $gstin, 2, 10) !== $pan) {
                $errors['pan'] = ['The PAN must match characters 3-12 of the GSTIN.'];
            }
        }

        $phone = $merged['phone'] ?? null;
        if ($phone !== null && !preg_match('/^[0-9+\-\s]{7,15}$/', (string) $phone)) {
            $errors['phone'] = ['Enter a valid phone number (digits, spaces, + or -).'];
        }

        $pincode = $merged['pincode'] ?? null;
        if ($pincode !== null && !preg_match('/^[1-9][0-9]{5}$/', (string) $pincode)) {
            $errors['pincode'] = ['Pincode must be six digits.'];
        }

        // Only a URL our own uploader produced — never an arbitrary/external one.
        $logo = $merged['logo_url'] ?? null;
        if ($logo !== null && !preg_match(self::LOGO_PATTERN, (string) $logo)) {
            $errors['logoUrl'] = ['Upload the logo through the image uploader; other addresses are not accepted.'];
        }

        if (isset($data['stateCode']) && $data['stateCode'] !== ($existing['state_code'] ?? null)
            && !isset($errors['stateCode']) && !$confirmedStateChange) {
            $errors['stateCode'] = [
                'Changing the state changes how GST is split (CGST+SGST vs IGST) on NEW orders. '
                . 'Existing orders and issued invoices keep the tax they already have. '
                . 'Resend with confirmStateCodeChange: true to proceed.',
            ];
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function present(array $row): array
    {
        $out = ['id' => $row['id']];
        foreach (self::COLUMNS as $field => $column) {
            $out[$field] = $row[$column] ?? null;
        }

        $missing = [];
        foreach (self::DOCUMENT_FIELDS as $field) {
            $value = $out[$field];
            if ($value === null || $value === '') {
                $missing[] = $field;
            }
        }

        $out['documentReadiness'] = ['ready' => $missing === [], 'missing' => $missing];

        // Document history (2026-09-22) — replaces the old `reprintsUseCurrentDetails` (always true, matching
        // the pre-this-feature behaviour). That is no longer accurate: an ALREADY-ISSUED invoice or credit
        // note now reprints with the seller details it was actually issued with, frozen — never today's
        // settings. Saving here only ever affects documents issued from this point on.
        //
        // pendingLegacySnapshots mirrors DocumentSellerSnapshot::gapCounts() exactly (the same live count the
        // save gate itself checks) — a non-zero count here means a save attempt will be refused with a 409,
        // so the screen can say so BEFORE the admin tries, not only after.
        $gaps = DocumentSellerSnapshot::gapCounts($row['id']);
        $out['historicalDocumentsProtected'] = $gaps['invoices'] === 0 && $gaps['creditNotes'] === 0;
        $out['pendingLegacySnapshots'] = ['invoices' => $gaps['invoices'], 'creditNotes' => $gaps['creditNotes']];
        $out['updatedAt'] = $row['updated_at'] ?? null;

        return $out;
    }
}
