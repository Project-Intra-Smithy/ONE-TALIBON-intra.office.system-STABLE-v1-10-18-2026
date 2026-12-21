<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Deployment\SecurityCatalog;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\DmsCollection;
use App\Models\DmsCustodian;
use App\Models\DmsDocument;
use App\Models\DmsDocumentVersion;
use App\Models\DmsFolder;
use App\Models\DmsStorageOperation;
use App\Models\Employee;
use App\Models\User;
use App\Services\InstitutionalDms\InstitutionalDmsService;
use App\Services\InstitutionalDms\InstitutionalDmsStorageService;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

final class InstitutionalDmsTest extends TestCase
{
    use RefreshDatabase;

    private function createDepartment(string $code, string $name): Department
    {
        return Department::query()->create([
            'code' => $code,
            'name' => $name,
            'is_active' => true,
        ]);
    }

    private function createActor(string $role, Department $department, string $slug): User
    {
        $user = User::query()->create([
            'name' => Str::title(str_replace('_', ' ', $slug)),
            'username' => $slug,
            'email' => $slug.'@talibon.test',
            'password' => Hash::make('Synthetic-Test-Password-2026'),
            'role' => $role,
            'is_active' => true,
            'account_status' => 'active',
        ]);

        Employee::query()->create([
            'employee_number' => 'EMP-'.Str::upper(Str::random(6)),
            'user_id' => $user->id,
            'department_id' => $department->id,
            'full_name' => 'Test '.Str::title(str_replace('_', ' ', $slug)),
            'position_title' => Str::title($role),
            'employment_status' => 'active',
        ]);

        return $user->fresh('employee');
    }

    private function fakePdf(string $name, string $content = 'Institutional DMS synthetic PDF bytes'): UploadedFile
    {
        $bytes = "%PDF-1.4\n1 0 obj <<>> endobj\n% {$content}\n%%EOF\n";

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    public function test_department_head_and_custodian_can_manage_collections_folders_and_immutable_versions_with_strict_access_boundaries(): void
    {
        Storage::fake('institutional_documents');

        $mpdc = $this->createDepartment('MPDC', 'Municipal Planning and Development Office');
        $otherDept = $this->createDepartment('ENGR', 'Municipal Engineering Office');

        $head = $this->createActor('department_head', $mpdc, 'mpdc_head');
        $staff = $this->createActor('employee', $mpdc, 'mpdc_staff');
        $custodianUser = $this->createActor('employee', $mpdc, 'mpdc_custodian');
        $outsiderHead = $this->createActor('department_head', $otherDept, 'engr_head');
        $sysAdmin = $this->createActor('system_admin', $otherDept, 'sys_admin');

        // 1. Ordinary staff cannot create collection
        $this->actingAs($staff)
            ->post('/documents/managed/collections', [
                'scope_type' => 'department',
                'name' => 'Unauthorized Collection',
            ])
            ->assertForbidden();

        // 2. Department head creates department collection
        $this->actingAs($head)
            ->post('/documents/managed/collections', [
                'scope_type' => 'department',
                'name' => 'MPDC Official Plans',
                'description' => 'Institutional planning records',
                'default_confidentiality' => 'internal',
            ])
            ->assertRedirect();

        $collection = DmsCollection::query()->where('name', 'MPDC Official Plans')->sole();
        $this->assertSame('department', $collection->scope_type);
        $this->assertSame($mpdc->id, $collection->department_id);

        // 3. Head designates same-office employee as department custodian
        $this->actingAs($head)
            ->post('/documents/managed/custodians', [
                'scope_type' => 'department',
                'user_id' => $custodianUser->id,
                'collection_id' => $collection->id,
            ])
            ->assertRedirect();

        // Custodian cannot onward-delegate to another employee
        $this->actingAs($custodianUser)
            ->post('/documents/managed/custodians', [
                'scope_type' => 'department',
                'user_id' => $staff->id,
            ])
            ->assertForbidden();

        // 4. Custodian creates nested folders (depth 0 -> depth 1)
        $this->actingAs($custodianUser)
            ->post("/documents/managed/collections/{$collection->public_id}/folders", [
                'name' => '2026 Plans',
            ])
            ->assertRedirect();

        $rootFolder = DmsFolder::query()
            ->where('collection_id', $collection->id)
            ->where('name', '2026 Plans')
            ->sole();
        $this->assertSame(0, $rootFolder->depth);

        $this->actingAs($custodianUser)
            ->post("/documents/managed/collections/{$collection->public_id}/folders", [
                'name' => 'AIP Submissions',
                'parent_folder_id' => $rootFolder->id,
            ])
            ->assertRedirect();

        $childFolder = DmsFolder::query()
            ->where('collection_id', $collection->id)
            ->where('name', 'AIP Submissions')
            ->sole();
        $this->assertSame(1, $childFolder->depth);
        $this->assertSame($rootFolder->id, $childFolder->parent_folder_id);

        // 5. Custodian uploads an internal document (v1) with separate DRRAS type, MPDC functional class, confidentiality, and reference
        $v1File = $this->fakePdf('aip-v1.pdf', 'AIP Version 1 Bytes');
        $this->actingAs($custodianUser)
            ->post("/documents/managed/collections/{$collection->public_id}/documents", [
                'title' => 'Annual Investment Program 2026',
                'folder_id' => $childFolder->id,
                'document_type_code' => 'PLN',
                'functional_classification_code' => 'PLN',
                'confidentiality' => 'internal',
                'external_reference' => 'SB-RES-2026-014',
                'thematic_tags' => ['climate change', 'drrm'],
                'change_summary' => 'Initial draft',
                'file' => $v1File,
            ])
            ->assertRedirect();

        $document = DmsDocument::query()->where('title', 'Annual Investment Program 2026')->sole();
        $this->assertSame(1, $document->current_version_number);
        $this->assertSame('PLN', $document->document_type_code);
        $this->assertSame('PLN', $document->functional_classification_code);
        $this->assertSame('internal', $document->confidentiality);
        $this->assertSame('SB-RES-2026-014', $document->external_reference);
        $this->assertSame(['climate change', 'drrm'], $document->thematic_tags);

        $v1 = DmsDocumentVersion::query()->where('dms_document_id', $document->id)->where('version_number', 1)->sole();
        $v1Bytes = Storage::disk('institutional_documents')->get($v1->storage_path);
        $this->assertSame(hash('sha256', (string) $v1Bytes), $v1->checksum_sha256);

        // 6. Upload immutable version 2; v1 bytes and checksum stay intact
        $v2File = $this->fakePdf('aip-v2.pdf', 'AIP Version 2 Revised Bytes');
        $this->actingAs($head)
            ->post("/documents/managed/documents/{$document->public_id}/versions", [
                'change_summary' => 'Added budget appendix',
                'file' => $v2File,
            ])
            ->assertRedirect();

        $document->refresh();
        $this->assertSame(2, $document->current_version_number);
        $v2 = DmsDocumentVersion::query()->where('dms_document_id', $document->id)->where('version_number', 2)->sole();
        $this->assertNotSame($v1->storage_path, $v2->storage_path);
        $this->assertNotSame($v1->checksum_sha256, $v2->checksum_sha256);

        // Same-office employee, department head, and system admin can all render Managed Files workspace without error
        $this->actingAs($staff)
            ->get("/documents?mode=managed&collection={$collection->public_id}&folder={$childFolder->public_id}&managed_document={$document->public_id}")
            ->assertOk();
        $this->actingAs($head)
            ->get("/documents?mode=managed&collection={$collection->public_id}")
            ->assertOk();
        $this->actingAs($sysAdmin)
            ->get('/documents?mode=managed')
            ->assertOk();

        // Same-office employee can download both v1 and v2 with security headers
        $dl1 = $this->actingAs($staff)->get("/documents/managed/versions/{$v1->public_id}/download");
        $dl1->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Content-SHA256', $v1->checksum_sha256);
        $this->assertSame($v1Bytes, $dl1->getContent());

        // Cross-office head is DENIED download (masked 404)
        $this->actingAs($outsiderHead)
            ->get("/documents/managed/versions/{$v1->public_id}/download")
            ->assertNotFound();

        // 7. Restricted document inside same folder: head & custodian allowed, ordinary staff & system_admin DENIED
        $restrictedFile = $this->fakePdf('restricted-memo.pdf', 'Confidential Staff Evaluation');
        $this->actingAs($head)
            ->post("/documents/managed/collections/{$collection->public_id}/documents", [
                'title' => 'Restricted Administrative Memo',
                'folder_id' => $childFolder->id,
                'document_type_code' => 'MEM',
                'functional_classification_code' => 'ADM',
                'confidentiality' => 'restricted',
                'file' => $restrictedFile,
            ])
            ->assertRedirect();

        $restrictedDoc = DmsDocument::query()->where('title', 'Restricted Administrative Memo')->sole();
        $restrictedVer = DmsDocumentVersion::query()->where('dms_document_id', $restrictedDoc->id)->sole();

        $this->actingAs($head)->get("/documents/managed/versions/{$restrictedVer->public_id}/download")->assertOk();
        $this->actingAs($custodianUser)->get("/documents/managed/versions/{$restrictedVer->public_id}/download")->assertOk();
        $this->actingAs($staff)->get("/documents/managed/versions/{$restrictedVer->public_id}/download")->assertNotFound();
        $this->actingAs($sysAdmin)->get("/documents/managed/versions/{$restrictedVer->public_id}/download")->assertNotFound();

        // Moving restricted doc to root folder does NOT expand access authority
        $this->actingAs($head)
            ->post("/documents/managed/documents/{$restrictedDoc->public_id}/move", [
                'folder_id' => null,
            ])
            ->assertRedirect();
        $this->actingAs($staff)->get("/documents/managed/versions/{$restrictedVer->public_id}/download")->assertNotFound();
        $this->actingAs($outsiderHead)->get("/documents/managed/versions/{$restrictedVer->public_id}/download")->assertNotFound();

        // 8. Spoofed PDF content is rejected before DB mutation
        $spoofed = UploadedFile::fake()->createWithContent('evil.pdf', '<?php echo "not a pdf";');
        $beforeCount = DmsDocument::query()->count();
        $this->actingAs($head)
            ->post("/documents/managed/collections/{$collection->public_id}/documents", [
                'title' => 'Spoofed Upload',
                'file' => $spoofed,
            ])
            ->assertSessionHasErrors('file');
        $this->assertSame($beforeCount, DmsDocument::query()->count());
    }

    public function test_folder_hierarchy_cycle_prevention_depth_recomputation_and_collection_isolation(): void
    {
        $dept = $this->createDepartment('PLAN', 'Planning Office');
        $head = $this->createActor('department_head', $dept, 'plan_head');
        $service = app(InstitutionalDmsService::class);

        $colA = $service->createCollection($head, ['scope_type' => 'department', 'name' => 'Collection A']);
        $colB = $service->createCollection($head, ['scope_type' => 'department', 'name' => 'Collection B']);

        $f1 = $service->createFolder($head, $colA, ['name' => 'Root A']);
        $f2 = $service->createFolder($head, $colA, ['name' => 'Child A', 'parent_folder_id' => $f1->id]);
        $f3 = $service->createFolder($head, $colA, ['name' => 'Grandchild A', 'parent_folder_id' => $f2->id]);
        $fOther = $service->createFolder($head, $colA, ['name' => 'Target Branch']);
        $fColB = $service->createFolder($head, $colB, ['name' => 'Other Collection Folder']);

        $this->assertSame(0, $f1->depth);
        $this->assertSame(1, $f2->depth);
        $this->assertSame(2, $f3->depth);

        // Self-move rejected
        try {
            $service->moveFolder($head, $f1, $f1->id);
            $this->fail('Expected self-parent folder move to be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Cyclic move (moving ancestor into its own descendant) rejected
        try {
            $service->moveFolder($head, $f1, $f3->id);
            $this->fail('Expected cyclic folder move to be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Cross-collection folder move rejected
        try {
            $service->moveFolder($head, $f2, $fColB->id);
            $this->fail('Expected cross-collection folder move to be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Valid move updates subtree depths atomically
        $service->moveFolder($head, $f2, $fOther->id);
        $f2->refresh();
        $f3->refresh();
        $this->assertSame($fOther->id, $f2->parent_folder_id);
        $this->assertSame(1, $f2->depth);
        $this->assertSame(2, $f3->depth);

        // Moving f2 to root drops f2->depth to 0 and f3->depth to 1
        $service->moveFolder($head, $f2, null);
        $f2->refresh();
        $f3->refresh();
        $this->assertNull($f2->parent_folder_id);
        $this->assertSame(0, $f2->depth);
        $this->assertSame(1, $f3->depth);

        // Duplicate active sibling rejected
        try {
            $service->createFolder($head, $colA, ['name' => '  child a  ']);
            $this->fail('Expected case-insensitive duplicate sibling folder to be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Direct SQL guard blocks cross-collection folder relocation even outside service layer
        try {
            DB::transaction(static function () use ($colB, $f1): void {
                DB::statement('UPDATE public.dms_folders SET collection_id = ? WHERE id = ?', [$colB->id, $f1->id]);
            });
            $this->fail('Expected PostgreSQL trigger to block cross-collection folder update.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('cannot move across collections', $e->getMessage());
        }
    }

    public function test_immutable_versions_cannot_be_updated_or_deleted_and_interrupted_storage_recovers_cleanly(): void
    {
        Storage::fake('institutional_documents');

        $dept = $this->createDepartment('RECS', 'Records Office');
        $head = $this->createActor('department_head', $dept, 'recs_head');
        $service = app(InstitutionalDmsService::class);
        $storage = app(InstitutionalDmsStorageService::class);

        $collection = $service->createCollection($head, ['scope_type' => 'department', 'name' => 'Official Custody']);
        $doc = $service->createDocument($head, $collection, $this->fakePdf('original.pdf', 'Immutable v1 bytes'), [
            'title' => 'Municipal Resolution 101',
        ]);
        $version = $doc->currentVersion;
        $this->assertNotNull($version);

        // PostgreSQL trigger blocks direct UPDATE on dms_document_versions
        try {
            DB::transaction(static function () use ($version): void {
                DB::statement('UPDATE public.dms_document_versions SET original_name = ? WHERE id = ?', ['tampered.pdf', $version->id]);
            });
            $this->fail('Expected immutable version UPDATE trigger violation.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('strictly immutable', $e->getMessage());
        }

        // PostgreSQL trigger blocks direct DELETE on dms_document_versions
        try {
            DB::transaction(static function () use ($version): void {
                DB::statement('DELETE FROM public.dms_document_versions WHERE id = ?', [$version->id]);
            });
            $this->fail('Expected immutable version DELETE trigger violation.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('strictly immutable', $e->getMessage());
        }

        // Simulate an interrupted staged write leaving orphan bytes on private disk
        $orphanPath = '2026/12/'.Str::uuid().'.pdf';
        Storage::disk('institutional_documents')->put($orphanPath, '%PDF-1.4 interrupted orphan');
        $orphanOp = DmsStorageOperation::query()->create([
            'operation_id' => (string) Str::uuid(),
            'dms_document_id' => $doc->id,
            'target_version_number' => 2,
            'storage_disk' => 'institutional_documents',
            'storage_path' => $orphanPath,
            'checksum_sha256' => hash('sha256', '%PDF-1.4 interrupted orphan'),
            'size_bytes' => strlen('%PDF-1.4 interrupted orphan'),
            'status' => DmsStorageOperation::STATUS_STAGED,
            'actor_user_id' => $head->id,
            'created_at' => now()->subMinutes(5),
        ]);

        $summary = $storage->recoverStagedOperations($head, 0);
        $this->assertSame(1, $summary['recovered']);
        $this->assertSame(0, $summary['cleanup_failed']);
        $this->assertSame(0, $summary['preserved_committed']);
        $this->assertSame(0, $summary['skipped_active']);

        $orphanOp->refresh();
        $this->assertSame(DmsStorageOperation::STATUS_RECOVERED, $orphanOp->status);
        $this->assertNotNull($orphanOp->finalized_at);
        $this->assertSame('interrupted_staged_write_orphan_removed', $orphanOp->failure_reason);
        $this->assertFalse(Storage::disk('institutional_documents')->exists($orphanPath));

        // Committed v1 bytes remain completely intact!
        $this->assertTrue(Storage::disk('institutional_documents')->exists($version->storage_path));
        $this->assertTrue(
            AuditLog::query()->where('action', 'dms.storage.recovered')->exists()
        );
    }

    public function test_reversible_archive_restore_and_institutional_continuity_on_personnel_transfer(): void
    {
        Storage::fake('institutional_documents');

        $deptA = $this->createDepartment('DEPTA', 'Department A');
        $deptB = $this->createDepartment('DEPTB', 'Department B');
        $headA = $this->createActor('department_head', $deptA, 'head_a');
        $custodian = $this->createActor('employee', $deptA, 'custodian_a');
        $staffA = $this->createActor('employee', $deptA, 'staff_a');
        $service = app(InstitutionalDmsService::class);

        $collection = $service->createCollection($headA, ['scope_type' => 'department', 'name' => 'Continuity Vault']);
        $grant = $service->grantCustodian($headA, [
            'scope_type' => 'department',
            'user_id' => $custodian->id,
        ]);

        $folder = $service->createFolder($custodian, $collection, ['name' => 'Annual Reports']);
        $doc = $service->createDocument($custodian, $collection, $this->fakePdf('report.pdf', 'Annual report content'), [
            'title' => '2026 Annual Report',
            'folder_id' => $folder->id,
        ]);
        $v1 = $doc->currentVersion;

        // Archive document: ordinary staff loses visibility, head retains archived visibility and can restore
        $service->archiveDocument($custodian, $doc, 'Superseded for review');
        $this->actingAs($staffA)->get("/documents/managed/versions/{$v1->public_id}/download")->assertNotFound();
        $this->actingAs($headA)->get("/documents/managed/versions/{$v1->public_id}/download")->assertOk();

        // Archive parent folder, then verify restoring document fails until parent folder is restored
        $service->archiveFolder($headA, $folder, 'Reorganizing');
        try {
            $service->restoreDocument($headA, $doc);
            $this->fail('Expected restore of document inside archived folder to fail.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $service->restoreFolder($headA, $folder);
        $service->restoreDocument($headA, $doc);
        $this->actingAs($staffA)->get("/documents/managed/versions/{$v1->public_id}/download")->assertOk();

        // Transfer custodian to Department B -> automatic permanent revocation!
        $custodian->employee->update(['department_id' => $deptB->id]);
        $grant->refresh();
        $this->assertNotNull($grant->revoked_at);
        $this->assertSame('department_transfer', $grant->revocation_reason);

        // Transferred former custodian loses access to Dept A's institutional documents
        $this->actingAs($custodian)->get("/documents/managed/versions/{$v1->public_id}/download")->assertNotFound();

        // Returning to Department A does NOT automatically reinstate prior custodian authority!
        $custodian->employee->update(['department_id' => $deptA->id]);
        $this->actingAs($custodian)
            ->post("/documents/managed/collections/{$collection->public_id}/folders", ['name' => 'Unauthorized After Return'])
            ->assertForbidden();

        // Institutional ownership continuity: Dept A head & staff still own and access all records uploaded by departed custodian!
        $doc->refresh();
        $this->assertSame($deptA->id, $doc->owner_department_id);
        $this->actingAs($headA)->get("/documents/managed/versions/{$v1->public_id}/download")->assertOk();
        $this->actingAs($staffA)->get("/documents/managed/versions/{$v1->public_id}/download")->assertOk();
    }

    public function test_non_destructive_feature_reversal_preserves_reads_and_blocks_mutations(): void
    {
        Storage::fake('institutional_documents');

        $dept = $this->createDepartment('FIN', 'Finance Office');
        $head = $this->createActor('department_head', $dept, 'fin_head');
        $service = app(InstitutionalDmsService::class);

        $collection = $service->createCollection($head, ['scope_type' => 'department', 'name' => 'Finance Records']);
        $doc = $service->createDocument($head, $collection, $this->fakePdf('budget.pdf', 'Budget PDF'), [
            'title' => 'Approved Annual Budget',
        ]);
        $v1 = $doc->currentVersion;

        // Disable feature switch non-destructively
        config()->set('institutional_dms.enabled', false);

        // Mutations fail closed with HTTP 503
        $this->actingAs($head)
            ->post('/documents/managed/collections', ['scope_type' => 'department', 'name' => 'Blocked'])
            ->assertStatus(503);
        $this->actingAs($head)
            ->post("/documents/managed/collections/{$collection->public_id}/folders", ['name' => 'Blocked Folder'])
            ->assertStatus(503);
        $this->actingAs($head)
            ->post("/documents/managed/documents/{$doc->public_id}/archive")
            ->assertStatus(503);

        // Existing workspace browsing, version downloads, Records Register, and Attached Files remain fully operational!
        $this->actingAs($head)->get('/documents?mode=managed')->assertOk();
        $this->actingAs($head)->get('/documents?mode=records')->assertOk();
        $this->actingAs($head)->get('/documents?mode=files')->assertOk();
        $this->actingAs($head)->get("/documents/managed/versions/{$v1->public_id}/download")->assertOk();
    }

    public function test_least_privilege_pg16_roles_enforce_append_only_versions_and_no_delete(): void
    {
        $contract = SecurityCatalog::contract();

        $appRelations = [];
        foreach ($contract['effective_relations'] as $row) {
            if (($row['rolname'] ?? null) === 'kirion_g1b_app') {
                $appRelations[$row['name']] = $row['rights'];
            }
        }

        // PostgreSQL effective_relations rights order:
        // [0:SELECT, 1:INSERT, 2:UPDATE, 3:DELETE, 4:TRUNCATE, 5:REFERENCES, 6:TRIGGER, ...]
        $versionsRights = $appRelations['public.dms_document_versions'] ?? null;
        $this->assertNotNull($versionsRights, 'Missing public.dms_document_versions in canonical security contract.');
        $this->assertStringStartsWith('{t,t,f,f,f,f,f,', (string) $versionsRights);

        foreach (['public.dms_collections', 'public.dms_folders', 'public.dms_documents'] as $table) {
            $rights = $appRelations[$table] ?? null;
            $this->assertNotNull($rights, "Missing {$table} in canonical security contract.");
            $this->assertStringStartsWith('{t,t,t,f,f,f,f,', (string) $rights);
        }

        foreach (['public.dms_custodians', 'public.dms_storage_operations'] as $table) {
            $rights = $appRelations[$table] ?? null;
            $this->assertNotNull($rights, "Missing {$table} in canonical security contract.");
            // Table-level UPDATE is false because only specific columns receive UPDATE privilege
            $this->assertStringStartsWith('{t,t,f,f,f,f,f,', (string) $rights);
        }

        $appColumns = [];
        foreach ($contract['effective_columns'] as $row) {
            if (($row['rolname'] ?? null) === 'kirion_g1b_app') {
                $appColumns[$row['name']] = $row['rights'];
            }
        }
        // effective_columns rights order: [0:SELECT, 1:INSERT, 2:UPDATE, 3:REFERENCES, ...]
        $this->assertStringStartsWith('{t,t,f,f,', (string) ($appColumns['public.dms_custodians.user_id'] ?? ''));
        $this->assertStringStartsWith('{t,t,f,f,', (string) ($appColumns['public.dms_custodians.authorization_reference'] ?? ''));
        $this->assertStringStartsWith('{t,t,t,f,', (string) ($appColumns['public.dms_custodians.revoked_at'] ?? ''));
        $this->assertStringStartsWith('{t,t,f,f,', (string) ($appColumns['public.dms_storage_operations.storage_path'] ?? ''));
        $this->assertStringStartsWith('{t,t,t,f,', (string) ($appColumns['public.dms_storage_operations.status'] ?? ''));
    }

    public function test_municipal_custodian_allows_direct_designation_and_preserves_optional_reference(): void
    {
        $dept = $this->createDepartment('MCR', 'Municipal Civil Registry');
        $admin = $this->createActor('system_admin', $dept, 'muni_admin');
        $employee = $this->createActor('employee', $dept, 'muni_cust');
        $secondEmployee = $this->createActor('employee', $dept, 'muni_cust_two');

        // Direct municipal custodian designation works without mandatory external LGU paperwork.
        $this->actingAs($admin)
            ->post('/documents/managed/custodians', [
                'scope_type' => 'municipal',
                'user_id' => $employee->id,
            ])
            ->assertRedirect();

        $custodian = DmsCustodian::query()->where('user_id', $employee->id)->where('scope_type', 'municipal')->sole();
        $this->assertNull($custodian->authorization_reference);

        // Optional / historical LGU reference remains preserved when supplied.
        $this->actingAs($admin)
            ->post('/documents/managed/custodians', [
                'scope_type' => 'municipal',
                'user_id' => $secondEmployee->id,
                'authorization_reference' => 'EO-2026-042',
            ])
            ->assertRedirect();

        $secondCustodian = DmsCustodian::query()->where('user_id', $secondEmployee->id)->where('scope_type', 'municipal')->sole();
        $this->assertSame('EO-2026-042', $secondCustodian->authorization_reference);

        // Municipal custodian can now create a municipal collection
        $this->actingAs($employee)
            ->post('/documents/managed/collections', [
                'scope_type' => 'municipal',
                'name' => 'Municipal Public Issuances',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('dms_collections', [
            'scope_type' => 'municipal',
            'name' => 'Municipal Public Issuances',
        ]);
    }

    public function test_failed_storage_cleanup_preserves_non_terminal_staged_state_and_allows_retryable_recovery(): void
    {
        $realDisk = Storage::fake('institutional_documents');

        $dept = $this->createDepartment('CUST', 'Records Custody Unit');
        $head = $this->createActor('department_head', $dept, 'cust_head');
        $service = app(InstitutionalDmsService::class);
        $storage = app(InstitutionalDmsStorageService::class);

        $collection = $service->createCollection($head, ['scope_type' => 'department', 'name' => 'Custody Verification']);
        $doc = $service->createDocument($head, $collection, $this->fakePdf('committed-v1.pdf', 'Committed immutable v1 bytes'), [
            'title' => 'Committed Custody Record',
        ]);
        $v1 = $doc->currentVersion;
        $this->assertNotNull($v1);
        $v1Bytes = (string) $realDisk->get($v1->storage_path);

        $orphanPath = '2026/12/'.Str::uuid().'.pdf';
        $orphanBytes = "%PDF-1.4\n% uncommitted orphan payload\n%%EOF\n";
        $realDisk->put($orphanPath, $orphanBytes);

        $orphanOp = DmsStorageOperation::query()->create([
            'operation_id' => (string) Str::uuid(),
            'dms_document_id' => $doc->id,
            'target_version_number' => 2,
            'storage_disk' => 'institutional_documents',
            'storage_path' => $orphanPath,
            'checksum_sha256' => hash('sha256', $orphanBytes),
            'size_bytes' => strlen($orphanBytes),
            'status' => DmsStorageOperation::STATUS_STAGED,
            'actor_user_id' => $head->id,
            'created_at' => now()->subMinutes(10),
        ]);

        // Isolated fault-injecting wrapper around the fake private disk.
        $faultDisk = new class($realDisk, $orphanPath)
        {
            public string $mode = 'none';

            public function __construct(
                private readonly object $inner,
                private readonly string $targetPath,
            ) {}

            public function exists(string $path): bool
            {
                if ($path === $this->targetPath && $this->mode === 'exists_throws') {
                    throw new RuntimeException('Simulated storage inspection I/O failure');
                }

                return (bool) $this->inner->exists($path);
            }

            public function delete(string|array $paths): bool
            {
                $matches = is_string($paths) ? $paths === $this->targetPath : in_array($this->targetPath, $paths, true);
                if ($matches) {
                    if ($this->mode === 'delete_returns_false') {
                        return false;
                    }
                    if ($this->mode === 'delete_throws') {
                        throw new RuntimeException('Simulated storage unlink permission failure');
                    }
                    if ($this->mode === 'delete_leaves_residual') {
                        // Simulate a driver reporting true while leaving orphan bytes behind on disk.
                        return true;
                    }
                }

                return (bool) $this->inner->delete($paths);
            }

            /** @param array<int, mixed> $arguments */
            public function __call(string $method, array $arguments): mixed
            {
                return $this->inner->{$method}(...$arguments);
            }
        };

        Storage::set('institutional_documents', $faultDisk);

        try {
            // 1. Rollback cleanup failure (delete returns false) must NOT mark operation terminal.
            $faultDisk->mode = 'delete_returns_false';
            $this->assertFalse($storage->rollbackStagedOperation($orphanOp, 'db_transaction_aborted', $head));

            $orphanOp->refresh();
            $this->assertSame(DmsStorageOperation::STATUS_STAGED, $orphanOp->status);
            $this->assertNull($orphanOp->finalized_at);
            $this->assertStringStartsWith('cleanup_failed: delete_returned_false:', (string) $orphanOp->failure_reason);
            $this->assertTrue($realDisk->exists($orphanPath));
            $this->assertTrue(
                AuditLog::query()
                    ->where('action', 'dms.storage.cleanup_failed')
                    ->where('outcome', 'failed')
                    ->exists()
            );

            // 2. Rollback cleanup failure (delete throws) keeps non-terminal staged status and records exception detail.
            $faultDisk->mode = 'delete_throws';
            $this->assertFalse($storage->rollbackStagedOperation($orphanOp, 'retry_rollback_aborted', $head));

            $orphanOp->refresh();
            $this->assertSame(DmsStorageOperation::STATUS_STAGED, $orphanOp->status);
            $this->assertNull($orphanOp->finalized_at);
            $this->assertStringStartsWith('cleanup_failed: delete_exception:', (string) $orphanOp->failure_reason);
            $this->assertTrue($realDisk->exists($orphanPath));

            // 3. Recovery catches residual bytes left behind despite a true return from delete().
            $faultDisk->mode = 'delete_leaves_residual';
            $residualSummary = $storage->recoverStagedOperations($head, 0);
            $this->assertSame([
                'recovered' => 0,
                'cleanup_failed' => 1,
                'preserved_committed' => 0,
                'skipped_active' => 0,
            ], $residualSummary);

            $orphanOp->refresh();
            $this->assertSame(DmsStorageOperation::STATUS_STAGED, $orphanOp->status);
            $this->assertNull($orphanOp->finalized_at);
            $this->assertStringStartsWith('cleanup_failed: residual_bytes_present:', (string) $orphanOp->failure_reason);
            $this->assertTrue($realDisk->exists($orphanPath));

            // 4. Recovery never misclassifies inspection exceptions as missing-orphan success.
            $faultDisk->mode = 'exists_throws';
            $inspectSummary = $storage->recoverStagedOperations($head, 0);
            $this->assertSame([
                'recovered' => 0,
                'cleanup_failed' => 1,
                'preserved_committed' => 0,
                'skipped_active' => 0,
            ], $inspectSummary);

            $orphanOp->refresh();
            $this->assertSame(DmsStorageOperation::STATUS_STAGED, $orphanOp->status);
            $this->assertNull($orphanOp->finalized_at);
            $this->assertStringStartsWith('cleanup_failed: inspection_failed:', (string) $orphanOp->failure_reason);

            // 5. Once storage fault clears, retryable recovery removes orphan bytes and transitions to terminal 'recovered'.
            $faultDisk->mode = 'none';
            $retrySummary = $storage->recoverStagedOperations($head, 0);
            $this->assertSame([
                'recovered' => 1,
                'cleanup_failed' => 0,
                'preserved_committed' => 0,
                'skipped_active' => 0,
            ], $retrySummary);

            $orphanOp->refresh();
            $this->assertSame(DmsStorageOperation::STATUS_RECOVERED, $orphanOp->status);
            $this->assertNotNull($orphanOp->finalized_at);
            $this->assertSame('interrupted_staged_write_orphan_removed', $orphanOp->failure_reason);
            $this->assertFalse($realDisk->exists($orphanPath));
            $this->assertTrue(
                AuditLog::query()
                    ->where('action', 'dms.storage.recovered')
                    ->where('outcome', 'allowed')
                    ->exists()
            );

            // 6. Staged row pointing to an already-committed version path reconciles to 'committed' without deleting bytes.
            $v2PreservedPath = '2026/12/'.Str::uuid().'.pdf';
            $v2PreservedBytes = "%PDF-1.4\n% committed v2 protected bytes\n%%EOF\n";
            $realDisk->put($v2PreservedPath, $v2PreservedBytes);

            $v2Preserved = DmsDocumentVersion::query()->create([
                'dms_document_id' => $doc->id,
                'version_number' => 2,
                'original_name' => 'committed-v2.pdf',
                'mime_type' => 'application/pdf',
                'extension' => 'pdf',
                'size_bytes' => strlen($v2PreservedBytes),
                'storage_disk' => 'institutional_documents',
                'storage_path' => $v2PreservedPath,
                'checksum_sha256' => hash('sha256', $v2PreservedBytes),
                'change_summary' => 'Committed version with unreconciled staged journal',
                'uploaded_by_user_id' => $head->id,
                'created_at' => now(),
            ]);

            $staleCommittedOp = DmsStorageOperation::query()->create([
                'operation_id' => (string) Str::uuid(),
                'dms_document_id' => $doc->id,
                'target_version_number' => 2,
                'storage_disk' => 'institutional_documents',
                'storage_path' => $v2Preserved->storage_path,
                'checksum_sha256' => $v2Preserved->checksum_sha256,
                'size_bytes' => $v2Preserved->size_bytes,
                'status' => DmsStorageOperation::STATUS_STAGED,
                'actor_user_id' => $head->id,
                'created_at' => now()->subMinutes(10),
            ]);

            $preservedSummary = $storage->recoverStagedOperations($head, 0);
            $this->assertSame([
                'recovered' => 0,
                'cleanup_failed' => 0,
                'preserved_committed' => 1,
                'skipped_active' => 0,
            ], $preservedSummary);

            $staleCommittedOp->refresh();
            $this->assertSame(DmsStorageOperation::STATUS_COMMITTED, $staleCommittedOp->status);
            $this->assertTrue($realDisk->exists($v2Preserved->storage_path));
            $this->assertSame($v2PreservedBytes, (string) $realDisk->get($v2Preserved->storage_path));
            $this->assertTrue($realDisk->exists($v1->storage_path));
            $this->assertSame($v1Bytes, (string) $realDisk->get($v1->storage_path));
        } finally {
            Storage::set('institutional_documents', $realDisk);
        }

        // Committed immutable v1 remains downloadable with exact SHA-256 after all failure/recovery passes.
        $dl = $this->actingAs($head)->get("/documents/managed/versions/{$v1->public_id}/download");
        $dl->assertOk()->assertHeader('X-Content-SHA256', $v1->checksum_sha256);
        $this->assertSame($v1Bytes, $dl->getContent());
    }

    public function test_concurrent_storage_staging_version_finalization_and_reconciliation_synchronization(): void
    {
        Storage::fake('institutional_documents');

        $dept = $this->createDepartment('SYNC', 'Concurrency Custody Office');
        $head = $this->createActor('department_head', $dept, 'sync_head');
        $service = app(InstitutionalDmsService::class);
        $storage = app(InstitutionalDmsStorageService::class);

        $collection = $service->createCollection($head, ['scope_type' => 'department', 'name' => 'Concurrent Custody']);
        $doc = $service->createDocument($head, $collection, $this->fakePdf('sync-v1.pdf', 'Sync v1 immutable payload'), [
            'title' => 'Synchronized Custody Document',
        ]);
        $v1 = $doc->currentVersion;
        $this->assertNotNull($v1);
        $v1Bytes = (string) Storage::disk('institutional_documents')->get($v1->storage_path);

        // Open a second independent PostgreSQL backend connection to verify cross-session advisory locking.
        $pgConfig = config('database.connections.pgsql');
        $this->assertIsArray($pgConfig);
        $peerPdo = (new PostgresConnector)->connect($pgConfig);

        $staged = null;

        try {
            // 1. Active stageUpload acquires a PostgreSQL session advisory lock visible to peer sessions.
            $v2File = $this->fakePdf('sync-v2.pdf', 'Sync v2 concurrent payload');
            $v2Descriptor = $storage->inspectUpload($v2File, 'file');
            $staged = $storage->stageUpload($head, $v2File, $v2Descriptor, $doc->id, 2);
            [$k1, $k2] = $storage->advisoryLockKeys($staged['operation_id']);

            // Peer PostgreSQL session must observe the active lock (pg_try_advisory_xact_lock returns false).
            $peerPdo->beginTransaction();
            $stmt = $peerPdo->prepare('SELECT pg_catalog.pg_try_advisory_xact_lock(?, ?) AS locked');
            $stmt->execute([$k1, $k2]);
            $this->assertFalse((bool) $stmt->fetchColumn());
            $peerPdo->rollBack();

            // Reconciler invoked while upload is actively staged must skip it without touching staged bytes.
            $duringActive = $storage->recoverStagedOperations($head, 0);
            $this->assertSame([
                'recovered' => 0,
                'cleanup_failed' => 0,
                'preserved_committed' => 0,
                'skipped_active' => 1,
            ], $duringActive);
            $this->assertTrue(Storage::disk('institutional_documents')->exists($staged['storage_path']));

            // Finalize version 2 cleanly inside a DB transaction using pre-commit verification.
            $v2 = DB::transaction(function () use ($storage, $doc, $head, $v2Descriptor, $staged): DmsDocumentVersion {
                $storage->assertStagedReadyForCommit(
                    $staged['operation_id'],
                    $staged['checksum_sha256'],
                    $staged['size_bytes'],
                );

                $version = DmsDocumentVersion::query()->create([
                    'dms_document_id' => $doc->id,
                    'version_number' => 2,
                    'original_name' => $v2Descriptor['original_name'],
                    'mime_type' => $v2Descriptor['mime'],
                    'extension' => $v2Descriptor['extension'],
                    'size_bytes' => $staged['size_bytes'],
                    'storage_disk' => $staged['storage_disk'],
                    'storage_path' => $staged['storage_path'],
                    'checksum_sha256' => $staged['checksum_sha256'],
                    'change_summary' => 'Concurrent-safe v2 commit',
                    'uploaded_by_user_id' => $head->id,
                    'created_at' => now(),
                ]);

                $doc->update([
                    'current_version_number' => 2,
                    'current_version_id' => $version->id,
                    'updated_by_user_id' => $head->id,
                ]);

                $storage->markCommitted($staged['operation_id'], $doc->id, 2);

                return $version;
            });

            $storage->releaseStageLock($staged['operation_id']);
            $staged = null;

            // After releaseStageLock, the peer PostgreSQL session can acquire the advisory lock immediately.
            $peerPdo->beginTransaction();
            $stmt = $peerPdo->prepare('SELECT pg_catalog.pg_try_advisory_xact_lock(?, ?) AS locked');
            $stmt->execute([$k1, $k2]);
            $this->assertTrue((bool) $stmt->fetchColumn());
            $peerPdo->rollBack();

            // 2. Cross-session simulation: peer worker session holds session advisory lock on an uncommitted staged op.
            $peerOpId = (string) Str::uuid();
            $peerPath = '2026/12/'.$peerOpId.'.pdf';
            $peerBytes = "%PDF-1.4\n% peer worker in-flight bytes\n%%EOF\n";
            Storage::disk('institutional_documents')->put($peerPath, $peerBytes);

            $peerOp = DmsStorageOperation::query()->create([
                'operation_id' => $peerOpId,
                'dms_document_id' => $doc->id,
                'target_version_number' => 3,
                'storage_disk' => 'institutional_documents',
                'storage_path' => $peerPath,
                'checksum_sha256' => hash('sha256', $peerBytes),
                'size_bytes' => strlen($peerBytes),
                'status' => DmsStorageOperation::STATUS_STAGED,
                'actor_user_id' => $head->id,
                'created_at' => now()->subMinutes(10),
            ]);

            [$pk1, $pk2] = $storage->advisoryLockKeys($peerOpId);
            $lockStmt = $peerPdo->prepare('SELECT pg_catalog.pg_try_advisory_lock(?, ?) AS locked');
            $lockStmt->execute([$pk1, $pk2]);
            $this->assertTrue((bool) $lockStmt->fetchColumn());

            // Connection 1 reconciler MUST skip the peer-locked active operation and keep its bytes intact.
            $peerLockedSummary = $storage->recoverStagedOperations($head, 0);
            $this->assertSame([
                'recovered' => 0,
                'cleanup_failed' => 0,
                'preserved_committed' => 0,
                'skipped_active' => 1,
            ], $peerLockedSummary);
            $this->assertTrue(Storage::disk('institutional_documents')->exists($peerPath));

            // Simulate peer worker process crash: release all statement handles and close peer PDO session
            // so PostgreSQL automatically releases its session advisory lock.
            $stmt = null;
            $lockStmt = null;
            $peerPdo = null;

            $unlocked = false;
            for ($attempt = 0; $attempt < 20; $attempt++) {
                $check = DB::transaction(static function () use ($pk1, $pk2): bool {
                    return (bool) DB::selectOne(
                        'SELECT pg_catalog.pg_try_advisory_xact_lock(?, ?) AS locked',
                        [$pk1, $pk2],
                    )->locked;
                });
                if ($check) {
                    $unlocked = true;
                    break;
                }
                usleep(25_000);
            }
            $this->assertTrue($unlocked, 'Expected PostgreSQL to release session advisory lock after peer disconnect.');

            // Now reconciler recovers the crashed peer worker's orphan cleanly.
            $afterCrashSummary = $storage->recoverStagedOperations($head, 0);
            $this->assertSame([
                'recovered' => 1,
                'cleanup_failed' => 0,
                'preserved_committed' => 0,
                'skipped_active' => 0,
            ], $afterCrashSummary);

            $peerOp->refresh();
            $this->assertSame(DmsStorageOperation::STATUS_RECOVERED, $peerOp->status);
            $this->assertFalse(Storage::disk('institutional_documents')->exists($peerPath));

            // Stale-commit fence: a delayed worker attempting to commit the already-recovered operation is rejected!
            try {
                DB::transaction(function () use ($storage, $peerOp): void {
                    $storage->assertStagedReadyForCommit(
                        $peerOp->operation_id,
                        $peerOp->checksum_sha256,
                        (int) $peerOp->size_bytes,
                    );
                });
                $this->fail('Expected stale commit against recovered operation to fail.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('no longer eligible for commit', $e->getMessage());
            }

            // 3. Subsequent legitimate version v3 finalizes cleanly alongside reconciliation, preserving v1, v2, and v3.
            $v3 = $service->addVersion($head, $doc->fresh(), $this->fakePdf('sync-v3.pdf', 'Sync v3 immutable payload'), 'Post-recovery v3');
            $postV3Summary = $storage->recoverStagedOperations($head, 0);
            $this->assertSame([
                'recovered' => 0,
                'cleanup_failed' => 0,
                'preserved_committed' => 0,
                'skipped_active' => 0,
            ], $postV3Summary);

            $doc->refresh();
            $this->assertSame(3, $doc->current_version_number);

            // Verify all three immutable versions remain intact and downloadable with exact SHA-256.
            $this->actingAs($head)->get("/documents/managed/versions/{$v1->public_id}/download")
                ->assertOk()
                ->assertHeader('X-Content-SHA256', $v1->checksum_sha256);
            $this->assertSame($v1Bytes, (string) Storage::disk('institutional_documents')->get($v1->storage_path));

            $this->actingAs($head)->get("/documents/managed/versions/{$v2->public_id}/download")
                ->assertOk()
                ->assertHeader('X-Content-SHA256', $v2->checksum_sha256);

            $this->actingAs($head)->get("/documents/managed/versions/{$v3->public_id}/download")
                ->assertOk()
                ->assertHeader('X-Content-SHA256', $v3->checksum_sha256);
        } finally {
            if ($staged !== null) {
                $storage->releaseStageLock($staged['operation_id']);
            }
            $peerPdo = null;
        }
    }
}
