<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class InvitationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    public function test_health_endpoint_returns_only_a_status_marker(): void
    {
        $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }

    public function test_catalog_lists_only_active_templates_and_packages(): void
    {
        $this->getJson('/api/v1/templates')->assertOk()
            ->assertJsonCount(22, 'data')
            ->assertJsonFragment(['slug' => 'mawar-sutra'])
            ->assertJsonFragment(['slug' => 'embun-pagi'])
            ->assertJsonFragment(['slug' => 'senja-asmara'])
            ->assertJsonFragment(['slug' => 'burgundy-rose'])
            ->assertJsonFragment(['slug' => 'wildflower-romance']);
        $this->getJson('/api/v1/packages')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.price_sen', 1900);
    }

    public function test_design_and_end_time_are_validated_and_stored(): void
    {
        $owner = User::factory()->create();
        $design = ['nameFont' => 'allura', 'primary' => '#aa2244', 'bodyTextColor' => '#174f74', 'accent' => '#cc8899', 'nameScale' => 120, 'nameWeight' => 500, 'textScale' => 110, 'letterSpacing' => 0.5, 'textAlign' => 'left', 'lineHeight' => 155, 'bodyFont' => 'playfair', 'textTone' => 'light', 'backgroundColor' => '#fff8ef', 'floralScale' => 110, 'floralOffsetX' => 4, 'floralOffsetY' => -2, 'floralRotation' => 6, 'floralOpacity' => 75, 'intro' => true, 'motion' => false];

        $id = $this->actingAs($owner)->postJson('/api/v1/me/invitations', [
            'template' => 'mawar-sutra',
            'content' => [
                'bride' => 'Alya',
                'groom' => 'Hakim',
                'date' => '2027-01-15',
                'time' => '11:00',
                'endTime' => '15:30',
                'venue' => 'WG Glassbox',
                'address' => 'Cyberjaya',
                'hashtag' => '#AlyaHakim2027',
                'couplePhoto' => 'data:image/jpeg;base64,AAAA',
                'musicUrl' => 'https://cdn.example.com/wedding.mp3',
                'schedule' => [['time' => '11:00', 'title' => 'Akad nikah', 'description' => 'Ketibaan keluarga', 'type' => 'akad-nikah', 'date' => '2027-01-15', 'endTime' => '12:00', 'venue' => 'Dewan Seri', 'address' => 'Cyberjaya', 'mapsUrl' => 'https://maps.google.com/?q=dewan', 'dressCode' => 'Baju Melayu', 'rsvpEnabled' => true]],
                'rsvpDeadline' => '2027-01-01',
                'design' => $design,
            ],
        ])->assertCreated()
            ->assertJsonPath('data.content.endTime', '15:30')
            ->assertJsonPath('data.content.venue', 'WG Glassbox')
            ->assertJsonPath('data.content.hashtag', '#AlyaHakim2027')
            ->assertJsonPath('data.content.schedule.0.title', 'Akad nikah')
            ->assertJsonPath('data.content.schedule.0.mapsUrl', 'https://maps.google.com/?q=dewan')
            ->assertJsonPath('data.content.design.nameFont', 'allura')
            ->assertJsonPath('data.content.design.bodyFont', 'playfair')
            ->assertJsonPath('data.content.design.bodyTextColor', '#174f74')
            ->assertJsonPath('data.content.design.nameWeight', 500)
            ->assertJsonPath('data.content.design.letterSpacing', 0.5)
            ->assertJsonPath('data.content.rsvpDeadline', '2027-01-01')
            ->json('data.id');

        foreach ([['nameFont' => 'comic-sans'], ['primary' => 'red'], ['bodyTextColor' => 'red'], ['nameScale' => 400], ['nameWeight' => 800], ['textScale' => 200], ['letterSpacing' => 4], ['textAlign' => 'justify'], ['lineHeight' => 200], ['bodyFont' => 'comic-sans'], ['textTone' => 'neon'], ['backgroundColor' => 'ivory'], ['floralScale' => 200], ['background' => 'data:image/svg+xml;base64,AAAA']] as $bad) {
            $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", ['content' => ['design' => $bad]])->assertUnprocessable();
        }
        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", ['content' => ['endTime' => '25:99']])->assertUnprocessable();
        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", ['content' => ['musicUrl' => 'http://example.com/song.mp3']])->assertUnprocessable();
        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", ['content' => ['schedule' => [['time' => '25:99', 'title' => 'Akad']]]])->assertUnprocessable();
        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", ['content' => ['schedule' => ['not-an-event']]])->assertUnprocessable();
    }

    public function test_luxury_flow_settings_are_validated_and_stored(): void
    {
        $owner = User::factory()->create();

        $id = $this->actingAs($owner)->postJson('/api/v1/me/invitations', [
            'template' => 'mawar-sutra',
            'content' => [
                'bride' => 'Alya',
                'groom' => 'Hakim',
                'flow' => 'storyboard',
                'hostsLine' => 'Encik Ahmad & Puan Aminah',
                'hostsIntro' => 'Kami menjemput anda ke majlis perkahwinan anakanda kami',
                'salamText' => 'Assalamualaikum Warahmatullahi Wabarakatuh',
                'prayerText' => 'Ya Allah, berkatilah majlis ini',
                'venueNote' => 'Parking di aras 2',
                'storyboard' => [
                    'cover' => 'curtain',
                    'hero' => 'crest',
                    'petals' => 'lush',
                    'dock' => 'ink',
                    'monogram' => 'letter',
                    'accent' => 'rose',
                    'timeline' => 'cards',
                    'motion' => false,
                    'showPrayer' => false,
                ],
                'design' => ['galleryScale' => 120, 'pageText' => ['gift' => 110]],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.content.flow', 'storyboard')
            ->assertJsonPath('data.content.hostsLine', 'Encik Ahmad & Puan Aminah')
            ->assertJsonPath('data.content.prayerText', 'Ya Allah, berkatilah majlis ini')
            ->assertJsonPath('data.content.venueNote', 'Parking di aras 2')
            ->assertJsonPath('data.content.storyboard.cover', 'curtain')
            ->assertJsonPath('data.content.storyboard.accent', 'rose')
            ->assertJsonPath('data.content.storyboard.timeline', 'cards')
            ->assertJsonPath('data.content.storyboard.motion', false)
            ->assertJsonPath('data.content.storyboard.showPrayer', false)
            ->assertJsonPath('data.content.design.galleryScale', 120)
            ->assertJsonPath('data.content.design.pageText.gift', 110)
            ->json('data.id');

        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", [
            'content' => ['bride' => 'Alya', 'storyboard' => ['cover' => 'iris']],
        ])->assertOk()->assertJsonPath('data.content.storyboard.cover', 'iris');

        foreach ([
            ['flow' => 'cinema'],
            ['storyboard' => ['cover' => 'explode']],
            ['storyboard' => ['accent' => 'rainbow']],
            ['storyboard' => ['timeline' => 'zigzag']],
            ['storyboard' => ['monogram' => 'signature']],
            ['hostsLine' => str_repeat('a', 200)],
            ['design' => ['galleryScale' => 200]],
            ['design' => ['pageText' => ['gift' => 400]]],
        ] as $bad) {
            $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", ['content' => $bad])->assertUnprocessable();
        }

    }

    public function test_home_content_feature_overrides_are_saved_and_validated(): void
    {
        $owner = User::factory()->create();
        $overrides = [
            'introEnabled' => true,
            'greetingEnabled' => false,
            'openingLineEnabled' => true,
        ];

        $id = $this->actingAs($owner)->postJson('/api/v1/me/invitations', [
            'template' => 'mawar-sutra',
            'content' => [
                'bride' => 'Alya',
                'flow' => 'storyboard',
                'homeContentOverrides' => $overrides,
            ],
        ])->assertCreated()
            ->assertJsonPath('data.content.homeContentOverrides.introEnabled', true)
            ->assertJsonPath('data.content.homeContentOverrides.greetingEnabled', false)
            ->assertJsonPath('data.content.homeContentOverrides.openingLineEnabled', true)
            ->json('data.id');

        $this->assertSame($overrides, Invitation::findOrFail($id)->content['homeContentOverrides']);

        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", [
            'content' => ['homeContentOverrides' => ['introEnabled' => 'yes']],
        ])->assertUnprocessable();
        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", [
            'content' => ['homeContentOverrides' => ['messageMs' => 'Unexpected field']],
        ])->assertUnprocessable();
    }

    public function test_luxury_scroll_flow_is_saved_and_returned(): void
    {
        $owner = User::factory()->create();
        $id = $this->actingAs($owner)->postJson('/api/v1/me/invitations', [
            'template' => 'mawar-sutra',
            'content' => ['bride' => 'Alya', 'flow' => 'luxury-scroll', 'storyboard' => ['hero' => 'crest']],
        ])->assertCreated()
            ->assertJsonPath('data.content.flow', 'luxury-scroll')
            ->assertJsonPath('data.content.storyboard.hero', 'crest')
            ->json('data.id');
        $this->actingAs($owner)->getJson('/api/v1/me/invitations')
            ->assertOk()->assertJsonFragment(['flow' => 'luxury-scroll']);
        $this->assertSame('luxury-scroll', Invitation::findOrFail($id)->content['flow']);
    }

    public function test_scroll_flow_is_saved_and_returned(): void
    {
        $owner = User::factory()->create();
        $id = $this->actingAs($owner)->postJson('/api/v1/me/invitations', [
            'template' => 'mawar-sutra',
            'content' => ['bride' => 'Alya', 'flow' => 'scroll', 'design' => ['primary' => '#112233'], 'scrollDesign' => ['primary' => '#aabbcc', 'buttonColor' => '#123456', 'buttonBorderColor' => '#234567', 'ampersandColor' => '#345678']],
        ])->assertCreated()->assertJsonPath('data.content.flow', 'scroll')
            ->assertJsonPath('data.content.design.primary', '#112233')
            ->assertJsonPath('data.content.scrollDesign.primary', '#aabbcc')
            ->assertJsonPath('data.content.scrollDesign.buttonColor', '#123456')
            ->assertJsonPath('data.content.scrollDesign.buttonBorderColor', '#234567')
            ->assertJsonPath('data.content.scrollDesign.ampersandColor', '#345678')->json('data.id');

        $this->actingAs($owner)->getJson('/api/v1/me/invitations')
            ->assertJsonFragment(['flow' => 'scroll']);
        $this->assertSame('scroll', Invitation::findOrFail($id)->content['flow']);
        $this->assertSame('#123456', Invitation::findOrFail($id)->content['scrollDesign']['buttonColor']);
        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", [
            'content' => ['bride' => 'Alya', 'scrollDesign' => ['nameScale' => 999]],
        ])->assertUnprocessable();
        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", [
            'content' => ['bride' => 'Alya', 'scrollDesign' => ['buttonColor' => 'invalid']],
        ])->assertUnprocessable();
    }

    public function test_card_display_and_countdown_settings_are_saved_and_validated(): void
    {
        $owner = User::factory()->create();
        $content = [
            'bride' => 'Alya',
            'greeting' => 'other',
            'greetingText' => 'Majlis keluarga',
            'countdownUnits' => ['hours', 'seconds'],
            'design' => ['nameFont' => 'monsieur-la-doulaise', 'bodyFont' => 'eb-garamond', 'navFont' => 'cherish', 'dateText' => "19 Disember\n10 Rejab", 'dateScale' => 80, 'eventScale' => 110, 'timeScale' => 90, 'detailsAlign' => 'right'],
        ];
        $id = $this->actingAs($owner)->postJson('/api/v1/me/invitations', ['template' => 'mawar-sutra', 'content' => $content])
            ->assertCreated()
            ->assertJsonPath('data.content.greetingText', 'Majlis keluarga')
            ->assertJsonPath('data.content.countdownUnits.1', 'seconds')
            ->assertJsonPath('data.content.design.dateText', "19 Disember\n10 Rejab")
            ->assertJsonPath('data.content.design.nameFont', 'monsieur-la-doulaise')
            ->assertJsonPath('data.content.design.bodyFont', 'eb-garamond')
            ->assertJsonPath('data.content.design.navFont', 'cherish')
            ->json('data.id');

        foreach ([
            ['countdownUnits' => []],
            ['countdownUnits' => ['days', 'days']],
            ['countdownUnits' => ['weeks']],
            ['greeting' => 'unknown'],
            ['design' => ['dateScale' => 151]],
            ['design' => ['detailsAlign' => 'justify']],
        ] as $invalid) {
            $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", ['content' => array_replace($content, $invalid)])->assertUnprocessable();
        }

    }

    public function test_shared_host_and_event_details_are_saved_and_validated(): void
    {
        $owner = User::factory()->create();
        $content = ['bride' => 'Alya', 'hostsLine' => 'Ahmad & Aminah', 'dressCode' => 'White', 'parkingNote' => 'Use the south entrance'];
        $id = $this->actingAs($owner)->postJson('/api/v1/me/invitations', ['template' => 'mawar-sutra', 'content' => $content])
            ->assertCreated()->assertJsonPath('data.content.hostsLine', $content['hostsLine'])
            ->assertJsonPath('data.content.dressCode', $content['dressCode'])
            ->assertJsonPath('data.content.parkingNote', $content['parkingNote'])->json('data.id');
        $this->assertSame($content['parkingNote'], Invitation::findOrFail($id)->content['parkingNote']);
        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", [
            'content' => ['bride' => 'Alya', 'dressCode' => str_repeat('x', 81)],
        ])->assertUnprocessable();
        $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", [
            'content' => ['bride' => 'Alya', 'parkingNote' => str_repeat('x', 201)],
        ])->assertUnprocessable();
    }

    public function test_luxury_detail_settings_are_stored_and_validated_independently(): void
    {
        $owner = User::factory()->create();
        $details = [
            'heroDate' => ['scale' => 80, 'align' => 'left'],
            'heroTime' => ['scale' => 110, 'align' => 'right'],
            'eventVenue' => ['scale' => 150, 'align' => 'center'],
        ];
        $id = $this->actingAs($owner)->postJson('/api/v1/me/invitations', [
            'template' => 'mawar-sutra',
            'content' => ['bride' => 'Alya', 'flow' => 'storyboard', 'design' => ['storyDetails' => $details]],
        ])->assertCreated()
            ->assertJsonPath('data.content.design.storyDetails', $details)
            ->json('data.id');

        foreach ([
            ['heroDate' => ['scale' => 151]],
            ['eventTime' => ['align' => 'justify']],
            ['unknown' => ['scale' => 100]],
        ] as $invalid) {
            $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", [
                'content' => ['bride' => 'Alya', 'design' => ['storyDetails' => $invalid]],
            ])->assertUnprocessable();
        }
    }

    public function test_gift_accounts_gift_list_and_gallery_are_validated_and_stored(): void
    {
        $owner = User::factory()->create();
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAAAAAA6fptVAAAACklEQVR4nGMAAQAABQABDQottAAAAABJRU5ErkJggg==';

        $id = $this->actingAs($owner)->postJson('/api/v1/me/invitations', [
            'template' => 'seri-kasih',
            'content' => [
                'bride' => 'Alya',
                'groom' => 'Hakim',
                'donationNote' => 'Terima kasih untuk salam kaut digital',
                'giftAccounts' => [
                    ['id' => 'a1', 'bank' => 'Maybank', 'accountNumber' => '1234567890', 'accountName' => 'Alya', 'qr' => $png],
                    ['id' => 'a2', 'bank' => "Touch 'n Go eWallet", 'accountNumber' => '0123456789'],
                ],
                'giftItems' => [
                    ['id' => 'g1', 'title' => 'Coffee Machine', 'url' => 'https://example.com/coffee', 'price' => 'RM 199', 'image' => $png],
                ],
                'galleryPhotos' => [$png, $png],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.content.giftAccounts.0.bank', 'Maybank')
            ->assertJsonPath('data.content.giftAccounts.1.accountNumber', '0123456789')
            ->assertJsonPath('data.content.giftItems.0.title', 'Coffee Machine')
            ->assertJsonCount(2, 'data.content.galleryPhotos')
            ->json('data.id');

        foreach ([
            ['giftItems' => [['title' => 'Bad link', 'url' => 'http://example.com/x']]],
            ['giftAccounts' => [['bank' => 'Maybank', 'qr' => 'https://example.com/qr.png']]],
            ['galleryPhotos' => [$png, $png, $png, $png, $png, $png]],
        ] as $bad) {
            $this->actingAs($owner)->putJson("/api/v1/me/invitations/{$id}", ['content' => $bad])->assertUnprocessable();
        }
    }

    public function test_invitation_management_requires_authentication(): void
    {
        $this->getJson('/api/v1/me/invitations')->assertUnauthorized();
        $this->postJson('/api/v1/me/invitations')->assertUnauthorized();
    }

    public function test_unpublished_invitations_are_not_public(): void
    {
        $invitation = $this->createInvitation('draft');

        $this->getJson("/api/v1/invitations/public/{$invitation->slug}")->assertNotFound();
    }

    public function test_public_rsvp_is_idempotent_and_does_not_expose_guest_details(): void
    {
        $invitation = $this->createInvitation('published');
        $invitation->update(['rsvp_enabled' => true]);
        $payload = ['guest_name' => 'Guest Example', 'attendance' => 'attending', 'pax' => 2, 'submission_key' => (string) Str::uuid()];

        $first = $this->postJson("/api/v1/invitations/public/{$invitation->slug}/rsvp", $payload)
            ->assertCreated()->assertJsonMissingPath('data.guest_name');
        $this->postJson("/api/v1/invitations/public/{$invitation->slug}/rsvp", $payload)
            ->assertOk()->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertDatabaseCount('rsvp_responses', 1);
    }

    public function test_public_rsvp_accepts_only_enabled_schedule_events_and_enforces_deadline(): void
    {
        $invitation = $this->createInvitation('published');
        $invitation->update([
            'rsvp_enabled' => true,
            'content' => [
                'bride' => 'Alya',
                'groom' => 'Hakim',
                'schedule' => [
                    ['title' => 'Akad Nikah', 'rsvpEnabled' => true],
                    ['title' => 'Resepsi', 'rsvpEnabled' => false],
                    null,
                    'malformed',
                ],
            ],
            'rsvp_deadline' => now()->addDay(),
        ]);
        $payload = [
            'guest_name' => 'Tetamu',
            'attendance' => 'attending',
            'pax' => 2,
            'submission_key' => (string) Str::uuid(),
        ];

        $this->postJson("/api/v1/invitations/public/{$invitation->slug}/rsvp", $payload + ['event_title' => 'Resepsi'])
            ->assertUnprocessable();
        $this->postJson("/api/v1/invitations/public/{$invitation->slug}/rsvp", $payload + ['event_title' => 'Akad Nikah'])
            ->assertCreated();
        $this->assertDatabaseHas('rsvp_responses', ['invitation_id' => $invitation->id, 'event_title' => 'Akad Nikah']);

        $invitation->update(['rsvp_deadline' => now()->subMinute()]);
        $this->postJson("/api/v1/invitations/public/{$invitation->slug}/rsvp", array_replace($payload, ['submission_key' => (string) Str::uuid()]))
            ->assertUnprocessable();
        $this->assertDatabaseCount('rsvp_responses', 1);
    }

    public function test_owner_can_list_rsvps_but_others_cannot(): void
    {
        $invitation = $this->createInvitation('published');

        $this->actingAs($invitation->user)->getJson("/api/v1/me/invitations/{$invitation->id}/rsvps")->assertOk();
        $this->actingAs(User::factory()->create())->getJson("/api/v1/me/invitations/{$invitation->id}/rsvps")->assertNotFound();
    }

    public function test_photobook_publish_lists_and_likes_once(): void
    {
        Storage::fake('public');
        $invitation = $this->createInvitation('published');
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAAAAAA6fptVAAAACklEQVR4nGMAAQAABQABDQottAAAAABJRU5ErkJggg==';

        $created = $this->postJson("/api/v1/invitations/public/{$invitation->slug}/photobook", [
            'sender_name' => 'Aina',
            'relationship' => 'Sahabat Pengantin',
            'note' => 'Selamat bernikah!',
            'image' => $png,
        ])->assertCreated()->assertJsonPath('data.sender_name', 'Aina');

        $photoId = $created->json('data.id');
        $fingerprint = str_repeat('a', 64);
        $this->postJson("/api/v1/invitations/public/{$invitation->slug}/photobook/photos/{$photoId}/like", [
            'fingerprint' => $fingerprint,
        ])->assertOk()->assertJsonPath('data.liked', true)->assertJsonPath('data.likes_count', 1);
        $this->postJson("/api/v1/invitations/public/{$invitation->slug}/photobook/photos/{$photoId}/like", [
            'fingerprint' => $fingerprint,
        ])->assertOk()->assertJsonPath('data.liked', false)->assertJsonPath('data.likes_count', 0);
        $this->getJson("/api/v1/invitations/public/{$invitation->slug}/photobook")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.current_page', 1);
        $this->assertDatabaseCount('photobook_photos', 1);
    }

    private function createInvitation(string $status): Invitation
    {
        return Invitation::create([
            'user_id' => User::factory()->create()->id,
            'template_id' => Template::where('slug', 'seri-kasih')->firstOrFail()->id,
            'slug' => 'alya-hakim-'.Str::lower(Str::random(5)),
            'status' => $status,
            'content' => ['bride' => 'Alya', 'groom' => 'Hakim'],
            'photobook_enabled' => true,
        ]);
    }
}
