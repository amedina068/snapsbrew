<?php

namespace Database\Seeders;

use App\Models\ApiLog;
use App\Models\Company;
use App\Models\Form;
use App\Models\Screenshot;
use App\Models\Snap;
use App\Models\SnapImport;
use App\Models\Template;
use App\Models\TemplateCollection;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * The known state of the Playwright end-to-end suite (tests/e2e).
 *
 * The user gets the factory password "password", and the repository is
 * public. The seeder runs only in the local, testing and e2e environments.
 */
class E2eSeeder extends Seeder
{
    public const USER_EMAIL = 'e2e@example.test';

    public const STARTER_TEMPLATE_TITLE = 'E2E Starter';

    public const OWN_TEMPLATE_TITLE = 'E2E Seeded Template';

    public const EDITOR_TEMPLATE_TITLE = 'E2E Editor Template';

    public const REPEATED_IDS_TEMPLATE_TITLE = 'E2E Repeated Ids Template';

    public const EMPTY_TEMPLATE_TITLE = 'E2E Empty Template';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing', 'e2e'])) {
            throw new RuntimeException('The E2E seeder creates a user with a public password. It runs only in the local, testing and e2e environments.');
        }

        $company = Company::factory()->create([
            'name' => 'E2E Diner',
        ]);

        $user = User::factory()->create([
            'name' => 'E2E Tester',
            'email' => self::USER_EMAIL,
            'company_id' => $company->id,
            'is_owner' => true,
        ]);

        // The editor spec types in these two layers. They do not overlap, so a
        // click on the canvas always reaches the layer that it names.
        Template::factory()->custom(600, 380)->withLayers([
            $this->textLayer('headline', 'First text', 60),
            $this->textLayer('subtitle', 'Second text', 220),
        ])->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'title' => self::EDITOR_TEMPLATE_TITLE,
        ]);

        // An older editor could give two layers the same id.
        Template::factory()->custom(600, 380)->withLayers([
            ['id' => 'id-7', ...$this->textLayer('headline', 'First text', 60)],
            ['id' => 'id-7', ...$this->textLayer('subtitle', 'Second text', 220)],
        ])->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'title' => self::REPEATED_IDS_TEMPLATE_TITLE,
        ]);

        Template::factory()->custom(600, 380)->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'title' => self::EMPTY_TEMPLATE_TITLE,
        ]);

        // A starting template has no user. The "New template" page lists it.
        Template::factory()->create([
            'user_id' => null,
            'company_id' => null,
            'title' => self::STARTER_TEMPLATE_TITLE,
            'width' => 1200,
            'height' => 630,
        ]);

        $template = Template::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'title' => self::OWN_TEMPLATE_TITLE,
            'width' => 1080,
            'height' => 1080,
        ]);

        $this->seedOneOfEachRecord($user, $template);
    }

    /**
     * One record for each detail page that accessibility.spec.ts opens. Each
     * record has a fixed UUID, so the spec knows the addresses.
     */
    private function seedOneOfEachRecord(User $user, Template $template): void
    {
        $owner = ['user_id' => $user->id, 'company_id' => $user->company_id];

        $this->setUuid($template, 1);

        $collection = TemplateCollection::factory()->create([...$owner, 'name' => 'E2E Collection']);
        $collection->templates()->attach($template);
        $this->setUuid($collection, 2);

        $form = Form::factory()->create([
            ...$owner,
            'formable_id' => $template->id,
            'title' => 'E2E Form',
        ]);
        $this->setUuid($form, 3);
        $form->update([
            'signed_url' => URL::signedRoute('signedEmbeddedForm', ['formUuid' => $form->uuid]),
            'submit_signed_url' => URL::signedRoute('submitSignedEmbeddedForm', ['formUuid' => $form->uuid]),
        ]);

        $this->setUuid(Form::factory()->create([
            ...$owner,
            'formable_id' => $collection->id,
            'formable_type' => TemplateCollection::class,
            'title' => 'E2E Collection Form',
        ]), 4);

        $this->setUuid(SnapImport::factory()->create([
            ...$owner,
            'template_id' => $template->id,
            'title' => 'E2E Import',
        ]), 5);

        $this->setUuid(Snap::factory()->create([...$owner, 'template_id' => $template->id]), 6);
        Snap::factory()->create([...$owner, 'template_id' => $template->id, 'status' => Snap::STATUS_FAILED]);

        $this->setUuid(Screenshot::factory()->create([...$owner, 'url' => 'https://example.com']), 7);
        $this->setUuid(ApiLog::factory()->create(['user_id' => $user->id, 'url' => 'https://example.com/api/snaps']), 8);
    }

    /** The HasUuid trait makes a random UUID on create, so set the value after it. */
    private function setUuid(Model $model, int $number): void
    {
        $model->forceFill(['uuid' => sprintf('00000000-0000-4000-8000-%012d', $number)])->save();
    }

    private function textLayer(string $key, string $text, int $positionY): array
    {
        return [
            'key' => $key,
            'properties' => [
                ['name' => 'textContent', 'value' => $text],
                ['name' => 'fontSize', 'value' => 30],
                ['name' => 'width', 'value' => 400],
                ['name' => 'height', 'value' => 60],
                ['name' => 'positionX', 'value' => 60],
                ['name' => 'positionY', 'value' => $positionY],
            ],
        ];
    }
}
