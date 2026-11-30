<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\Company;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\ManuscriptService;
use App\Support\BillBranding;
use Database\Factories\CompanyFactory;
use GdImage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * Bill messages and branding (owner, 2026-11-30) — App\Support\BillBranding
 * and Settings → Bill Printing: the two standing warnings, the company's own
 * short message, the complaints/support number, logo colours (with a manual
 * override) and the faded logo watermark.
 */
class BillBrandingTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    private const string MESSAGE = 'Merry Christmas and a happy new year from all of us!';

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();
        Company::forgetCache();
        BillBranding::flush();
    }

    protected function tearDown(): void
    {
        Company::forgetCache();
        BillBranding::flush();

        parent::tearDown();
    }

    private function actingAsRole(string $role): void
    {
        $user = User::query()->where('email', 'kelvin@shalomtech.dev')->firstOrFail();
        TenantUser::query()->where('user_id', $user->id)->update(['role' => $role]);

        $this->actingAs($user);
    }

    /** A green disc with an orange bar on a transparent background. */
    private function logo(): GdImage
    {
        $image = imagecreatetruecolor(200, 150);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 255, 255, 127));
        imagealphablending($image, true);
        imagefilledellipse($image, 75, 75, 130, 130, imagecolorallocate($image, 22, 140, 70));
        imagefilledrectangle($image, 115, 60, 195, 90, imagecolorallocate($image, 240, 130, 20));

        return $image;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function renderStrip(array $overrides = []): string
    {
        $data = app(ManuscriptService::class)->sampleBillData();

        return view('pdf.bills.strip', [...$data, 'strip_size' => 'third', ...$overrides])->render();
    }

    public function test_the_logos_main_and_accent_colours_are_picked(): void
    {
        $colours = BillBranding::pickColors($this->logo());

        $this->assertSame('#168c46', $colours['primary']);
        $this->assertSame('#f08214', $colours['accent']);
    }

    public function test_a_colour_too_light_for_white_text_is_darkened(): void
    {
        $readable = BillBranding::readableOn('#ffe066', '#ffffff', 4.5);

        $this->assertGreaterThanOrEqual(4.5, BillBranding::contrast($readable, '#ffffff'));
        $this->assertSame('#1e3a8a', BillBranding::readableOn('#1e3a8a', '#ffffff', 4.5), 'An already readable colour is left alone.');
    }

    public function test_the_watermark_is_a_faded_png(): void
    {
        $uri = BillBranding::fade($this->logo(), 0.08);

        $this->assertNotNull($uri);
        $this->assertStringStartsWith('data:image/png;base64,', $uri);

        $faded = imagecreatefromstring(base64_decode(substr($uri, strlen('data:image/png;base64,'))));
        $this->assertInstanceOf(GdImage::class, $faded);
        // The middle of the disc is now almost fully transparent (alpha ~117 of 127).
        $alpha = (imagecolorat($faded, 75, 75) >> 24) & 0x7F;
        $this->assertGreaterThanOrEqual(110, $alpha);
    }

    public function test_both_warnings_print_by_default_and_each_can_be_switched_off(): void
    {
        $company = CompanyFactory::new()->current(['momo_number' => '677000000', 'bill_note_receipt' => true, 'bill_note_momo' => true]);

        $this->assertSame(['Never pay without an official receipt.', 'Send MoMo only to the number on this bill.'], BillBranding::notes($company));

        $company->bill_note_receipt = false;
        $this->assertSame(['Send MoMo only to the number on this bill.'], BillBranding::notes($company));

        $company->bill_note_momo = false;
        $this->assertSame([], BillBranding::notes($company));
    }

    public function test_the_momo_warning_needs_a_momo_number(): void
    {
        $company = CompanyFactory::new()->current(['momo_number' => null, 'bill_note_momo' => true, 'bill_note_receipt' => false]);

        $this->assertSame([], BillBranding::notes($company));
    }

    public function test_the_bill_carries_the_messages_the_support_number_and_the_chosen_colour(): void
    {
        CompanyFactory::new()->current([
            'momo_number' => '677000000',
            'tech_number' => '677440670',
            'bill_note_custom' => self::MESSAGE,
            'bill_color_primary' => '#7a1f5c',
            'bill_watermark' => 'light',
        ]);
        BillBranding::flush();

        $html = $this->renderStrip();

        $this->assertStringContainsString('Never pay without an official receipt.', $html);
        $this->assertStringContainsString('Send MoMo only to the number on this bill.', $html);
        $this->assertStringContainsString(self::MESSAGE, $html);
        $this->assertStringContainsString('COMPLAINTS / SUPPORT', $html);
        $this->assertStringContainsString('677440670', $html);
        $this->assertStringContainsString('#7a1f5c', $html);
    }

    public function test_no_support_line_when_no_number_is_set(): void
    {
        CompanyFactory::new()->current(['tech_number' => null]);
        BillBranding::flush();

        $this->assertStringNotContainsString('COMPLAINTS / SUPPORT', $this->renderStrip());
        $html = view('pdf.bills.compact', app(ManuscriptService::class)->sampleBillData())->render();
        $this->assertStringNotContainsString('support:', $html);
    }

    public function test_settings_save_the_messages_colours_and_watermark(): void
    {
        CompanyFactory::new()->current();
        $this->actingAsRole('admin');

        $this->patch('/settings/bill-printing', [
            'bill_template' => 'classic',
            'bills_per_page' => 3,
            'bill_note_receipt' => '0',
            'bill_note_momo' => '1',
            'bill_note_custom' => self::MESSAGE,
            'bill_color_primary' => '#123456',
            'bill_color_accent' => '',
            'bill_watermark' => 'very_light',
        ])->assertSessionHasNoErrors()->assertRedirect(route('settings.bill-printing.edit'));

        $company = Company::query()->firstOrFail();
        $this->assertFalse($company->bill_note_receipt);
        $this->assertTrue($company->bill_note_momo);
        $this->assertSame(self::MESSAGE, $company->bill_note_custom);
        $this->assertSame('#123456', $company->bill_color_primary);
        $this->assertNull($company->bill_color_accent);
        $this->assertSame('very_light', $company->bill_watermark);
    }

    public function test_a_message_too_long_for_the_bill_or_a_bad_colour_is_refused(): void
    {
        CompanyFactory::new()->current();
        $this->actingAsRole('admin');

        $this->patch('/settings/bill-printing', [
            'bill_template' => 'classic',
            'bills_per_page' => 3,
            'bill_note_custom' => str_repeat('a', Company::BILL_NOTE_MAX + 1),
            'bill_color_primary' => 'green',
            'bill_watermark' => 'heavy',
        ])->assertSessionHasErrors(['bill_note_custom', 'bill_color_primary', 'bill_watermark']);
    }

    public function test_the_settings_page_shows_the_branding_choices(): void
    {
        CompanyFactory::new()->current(['bill_note_custom' => self::MESSAGE, 'tech_number' => '677440670']);
        $this->actingAsRole('admin');

        $this->get('/settings/bill-printing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('branding.note_custom', self::MESSAGE)
                ->where('branding.note_max', Company::BILL_NOTE_MAX)
                ->where('branding.support', '677440670')
                ->where('branding.watermarks', Company::BILL_WATERMARKS)
                ->has('branding.logo_colors.primary'));
    }

    public function test_each_sheet_layout_has_a_preview(): void
    {
        CompanyFactory::new()->current(['bill_note_custom' => self::MESSAGE]);
        $this->actingAsRole('agent');

        foreach ([2, 3, 4] as $density) {
            $response = $this->get("/settings/bill-printing/preview-sheet/{$density}");
            $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }

        $this->get('/settings/bill-printing/preview-sheet/5')->assertNotFound();
    }
}
