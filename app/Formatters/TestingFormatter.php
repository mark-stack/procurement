<?php

namespace App\Formatters;

use App\Enums\GradeEnums;
use App\Enums\MaterialEnums;
use App\Enums\MeasurementUnitEnums;
use App\Enums\NestingEnums;
use App\Enums\ProductEnums;
use App\Enums\SurfaceEnums;
use App\Imports\ExcelImport;
use App\Models\Batch;
use App\Models\Business;
use App\Models\Offcut;
use App\Models\Piece;
use App\Models\Project;
use App\Models\RawMaterialQuote;
use App\Models\User;
use Maatwebsite\Excel\Facades\Excel;

class TestingFormatter
{
    /**
     * A business with no import templates, which is what registration creates.
     *
     * A test that uploads a spreadsheet has to record the template that reads it first -
     * recordExampleTemplates() in tests/Pest.php does that with the calibrated examples. A test about
     * a business with NO template is testing TemplateLearningService, which is what now happens when
     * an upload matches nothing.
     *
     * This took a second argument, $adminSetupComplete, which every caller passed true to except the
     * handful about onboarding. There is no such state now - see the migration that dropped the
     * column - so the argument went with it rather than becoming a parameter nothing reads.
     */
    public function createBusiness(string $name): Business
    {
        /*
         * A test business is an established company, so its domain is approved - a colleague joining it
         * is let straight in, as they would be at any real customer. Tests about the approval step
         * clear the column themselves.
         *
         * Two of the same name are two businesses to the test that asks for them, but a domain is
         * unique, so the second one gets a numbered domain rather than failing the insert.
         */
        $domain = str_replace(' ', '-', $name).'.com';

        for ($copy = 2; Business::query()->where('domain', $domain)->exists(); $copy++) {
            $domain = str_replace(' ', '-', $name).'-'.$copy.'.com';
        }

        return Business::create([
            'name' => $name,
            'domain' => $domain,
            'domain_approved_at' => now(),
            //Fixtures have answered the workshop-stock question - the tests about it clear this
            'workshop_stock_answered_at' => now(),
            /*
             * Weekends only, not the column's Australian default. These businesses are dated off
             * today, and a deadline counted back across Christmas or Easter would land somewhere
             * different depending on the week the suite happens to run. The tests about holidays
             * name their country themselves.
             */
            'country' => null,
        ]);
    }

    public function createUser(bool $isAdmin, int $id, Business $business, bool $emailVerified): User
    {
        /*
         * is_admin is the flag the application reads - see User::isAdmin(). The address is kept in
         * step with it because a few tests still assert on who mail was addressed to, but it is no
         * longer what makes this user an admin.
         */
        return User::factory()->create([
            'name' => 'Mark',
            'email' => $isAdmin
                ? config('env.admin_email')
                : ($id.'@'.$business->domain),
            'is_admin' => $isAdmin,
            'business_id' => $business->id,
            'email_verified_at' => $emailVerified ? now() : null,
        ]);
    }

    public function createProject(User $user): Project
    {
        return Project::create([
            'name' => 'some project',
            'user_id' => $user->id,
            'reference' => 'ref',
            'date_materials_required' => null,
            //Required of every project created through the form, so a fixture without one is unreal
            'date_fabrication_begins' => now()->addMonth()->toDateString(),
            'tentative' => true,
            'done' => false,
        ]);
    }

    public function piecePfc(int $nominalHeight, int $length, int $qty, Project $project, object $dataClassificationService): array
    {
        $description = $nominalHeight.'PFC';
        $generalProductMatches = $dataClassificationService->findGeneralProductMatchesFromText($description, $project->user);

        return [
            'description' => $description,
            'material' => MaterialEnums::PLAIN_CARBON_STEEL->value,
            'grade' => GradeEnums::GR300,
            'surface' => SurfaceEnums::NONE,
            'nominal_units' => MeasurementUnitEnums::MILLIMETERS,
            'nominal_length' => null,
            'precise_length' => null,
            'nominal_width' => null,
            'precise_width' => null,
            'nominal_height' => $nominalHeight,
            'precise_height' => null,
            'length_required' => $length,
            'width_required' => null,
            'sub_qty' => $qty,
            'project_id' => $project->id,
            'general_product_matches' => serialize($generalProductMatches),
            'assembly_mark' => 'on the thing',
        ];
    }

    public function sampleBOM(Project $project, object $dataClassificationService, array $nest): array
    {
        $bom = [];
        foreach ($nest as $items) {
            $bom[] = $this->piecePfc(200, $items[0], $items[1], $project, $dataClassificationService);
        }

        return $bom;
    }

    public function createRawMaterialQuote(array $row, object $dataClassificationService, Project $project)
    {
        $productCategory = $dataClassificationService->findProductConfigFromText($row['description']);
        $productCategory = $productCategory ? $productCategory['productCategory'] : null;

        return RawMaterialQuote::create([
            'csv_index' => 999,
            'description' => $row['description'],
            'product_category' => $productCategory,
            'material' => $row['material'] ?? null,
            'grade' => $row['grade'] ?? null,
            'surface' => $row['surface'] ?? null,
            'nominal_units' => $dataClassificationService->findMeasurementUnit($productCategory),
            'length_required' => $row['length_required'] ?? null,
            'width_required' => $row['width_required'] ?? null,
            'sub_qty' => $row['sub_qty'],
            'project_id' => $project->id,
            'general_product_matches' => serialize($row['general_product_matches']),
            'assembly_mark' => $row['assembly_mark'] ?? '',
        ]);
    }

    public function createPieces(array $sampleBOM, Project $project, object $dataClassificationService): array
    {
        $pieces = [];

        foreach ($sampleBOM as $row) {
            $rawMaterialQuote = $this->createRawMaterialQuote($row, $dataClassificationService, $project);

            //Create piece
            $piece = $this->createPiece($project, $rawMaterialQuote, $row);
            $pieces[] = $piece;
        }

        return $pieces;
    }

    public function createPiece(Project $project, RawMaterialQuote $rawMaterialQuote, array $row): Piece
    {
        $lengthRequired = $row['length_required'];
        $widthRequired = $row['width_required'];

        return Piece::create([
            'project_id' => $project->id,
            'raw_material_quote_id' => $rawMaterialQuote->id,
            'product_category' => $rawMaterialQuote->product_category,
            'material' => $rawMaterialQuote->material,
            'grade' => $rawMaterialQuote->grade->value,
            'surface' => SurfaceEnums::NONE->value,
            'nominal_units' => MeasurementUnitEnums::MILLIMETERS->value,
            'nesting_algo' => NestingEnums::METERAGE,
            'nominal_length' => $row['length_required'] ?? null,
            'precise_length' => $row['precise_length'] ?? null,
            'nominal_width' => $row['nominal_width'] ?? null,
            'precise_width' => $row['precise_width'] ?? null,
            'nominal_height' => $row['nominal_height'] ?? null,
            'precise_height' => $row['precise_height'] ?? null,
            'actual_length' => $lengthRequired < 20 ? ($lengthRequired * 1000) : $lengthRequired,
            'actual_width' => $widthRequired < 20 ? ($widthRequired * 1000) : $widthRequired,
            'wall' => $row['wall'] ?? null,
            'kg_per_m' => $row['kg_per_m'] ?? null,
            'actual_qty' => $row['sub_qty'],
        ]);
    }

    public function csvArray(): ?array
    {
        /**
         * The "Project Quote" template names 'Monthly budget excel' as its testFile.
         * That workbook used to be read from storage, which isn't committed, so the
         * fixture went missing and every caller got a null. It ships with the repo
         * as the public example file, so read it from there instead.
         */
        $filePath = base_path('public/examples/material_list.xlsx');

        if (! is_file($filePath)) {
            //Fail here rather than handing callers a null to trip over later
            throw new \RuntimeException("Test fixture is missing: {$filePath}");
        }

        return \App\Services\SheetReader::firstSheet($filePath);
    }

    public function create_offcut_200PFC(int $length, int $batchFromId): Offcut
    {
        //A mark is unique per business, so the offcut has to know whose yard it is sitting in
        $businessId = Batch::find($batchFromId)?->user?->business_id;

        return Offcut::create([
            'batch_from_id' => $batchFromId,
            'batch_to_id' => null,
            'business_id' => $businessId,
            'piece_to_id' => null,
            'product_category' => ProductEnums::PFC,
            'material' => MaterialEnums::PLAIN_CARBON_STEEL,
            'grade' => GradeEnums::GR300,
            'surface' => SurfaceEnums::NONE,
            'nominal_length' => null,
            'precise_length' => null,
            'nominal_width' => null,
            'precise_width' => null,
            'nominal_height' => 200,
            'precise_height' => null,
            'wall' => null,
            'length' => $length,

            "unique_mark" => (new UniqueLetterIDGenerator)->generate(ProductEnums::PFC->value, $businessId),
        ]);
    }
}
