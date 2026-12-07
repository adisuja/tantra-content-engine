<?php

declare(strict_types=1);

use App\Enums\SocialAccount\Platform;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Tantra\Gateway\GatewaySignature;
use App\Tantra\Review\Models\ReviewItem;
use App\Tantra\Review\Models\WorkspaceSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

// tantra: one key for the batch push (Adi 2026-12-07). A teammate's CRM key (content:write) gets an import session through the
// signed gateway, then pushes uploads and a batch to the signed addresses, which run as the Account owner.

const SIGNED_IMPORT_SECRET = 'signed-import-secret-0123456789abcdef-xyz';
const SIGNED_IMPORT_CLERK = 'user_SignedImport01234567';

function importSession(object $test, string $scopes = 'content:read,content:write'): TestResponse
{
    $path = '/api/gateway/tantra/import-session';
    $sig = GatewaySignature::sign(SIGNED_IMPORT_SECRET, 'k1', time(), 'ws_crm_team', SIGNED_IMPORT_CLERK, $scopes, 'POST', $path, '');

    return $test->call('POST', $path, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_TANTRA_SIGNATURE' => $sig,
        'HTTP_X_TANTRA_WORKSPACE' => 'ws_crm_team',
        'HTTP_X_TANTRA_MEMBER' => SIGNED_IMPORT_CLERK,
        'HTTP_X_TANTRA_SCOPES' => $scopes,
    ], '');
}

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    config(['tantra_gateway.enabled' => true, 'tantra_gateway.secrets' => ['k1' => SIGNED_IMPORT_SECRET]]);

    $result = createApiTestToken();
    $this->owner = $result['user'];
    subscribeAccount($this->owner->account);
    $this->adi = $result['workspace'];

    // Nelbin: a teammate in the owner's Account, signed in to the CRM, with his own workspace.
    $this->teammate = User::factory()->create(['account_id' => $this->owner->account_id, 'clerk_user_id' => SIGNED_IMPORT_CLERK]);
    $this->nelbin = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->teammate->id, 'name' => 'Nelbin']);
    $this->nelbin->members()->attach($this->teammate->id, membershipPivot('admin'));
    $this->nelbin->members()->attach($this->owner->id, membershipPivot('admin'));
    $this->teammate->forceFill(['current_workspace_id' => $this->nelbin->id])->save();

    WorkspaceSettings::query()->create(['workspace_id' => $this->adi->id, 'brand_profile_key' => 'adi', 'review_owner_user_id' => $this->owner->id]);
    WorkspaceSettings::query()->create(['workspace_id' => $this->nelbin->id, 'brand_profile_key' => 'nelbin', 'review_owner_user_id' => $this->teammate->id]);
    SocialAccount::factory()->create(['workspace_id' => $this->nelbin->id, 'platform' => Platform::LinkedIn]);
});

it('gives a teammate with content:write signed import addresses and pushes a batch with them', function () {
    $urls = importSession($this)->assertCreated()->json('data');

    expect($urls)->toHaveKeys(['expires_at', 'profiles', 'uploads', 'previews', 'batches', 'results']);

    $this->getJson($urls['profiles'])->assertOk()->assertJsonFragment(['profile' => 'nelbin']);

    $token = $this->post($urls['uploads'], ['workspace_id' => $this->nelbin->id, 'media' => UploadedFile::fake()->image('n1.png', 1080, 1350)], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.upload_token');

    $this->post($urls['previews'], ['workspace_id' => $this->nelbin->id, 'batch' => '8', 'post' => 'N1', 'file' => UploadedFile::fake()->image('n1.jpg')], ['Accept' => 'application/json'])
        ->assertCreated();

    $this->postJson($urls['batches'], ['engine_batch_id' => '8', 'title' => 'Batch 8', 'posts' => [[
        'engine_post_id' => 'N1', 'profile' => 'nelbin', 'platform' => 'linkedin', 'date' => '2026-12-09', 'time' => '08:30',
        'tz' => 'America/New_York', 'text' => 'Post N1 body.', 'first_comment' => 'First comment.', 'format' => 'Image',
        'upload_tokens' => [$token],
    ]]])->assertOk()->assertJsonPath('data.items.0.outcome', 'created');

    expect(ReviewItem::query()->sole()->workspace_id)->toBe($this->nelbin->id);

    $this->getJson($urls['results'].'&batch=8')->assertOk();
});

it('needs content:write for an import session', function () {
    importSession($this, 'content:read')->assertForbidden()->assertJsonPath('code', 'missing_scope');
});

it('refuses a tampered, expired or unsigned import address', function () {
    $urls = importSession($this)->assertCreated()->json('data');

    $this->getJson(str_replace('member=', 'member=x', $urls['profiles']))->assertForbidden()->assertJsonPath('code', 'bad_signature');
    $this->getJson(route('tantra.signed.profiles', ['account' => $this->owner->account_id, 'member' => $this->teammate->id]))->assertForbidden();

    $this->travel(121)->minutes();
    $this->getJson($urls['profiles'])->assertForbidden()->assertJsonPath('code', 'bad_signature');
});

it('keeps uploads inside the Account', function () {
    $urls = importSession($this)->assertCreated()->json('data');
    $other = Workspace::factory()->create();

    $this->post($urls['uploads'], ['workspace_id' => $other->id, 'media' => UploadedFile::fake()->image('x.png')], ['Accept' => 'application/json'])
        ->assertNotFound();
});

it('stops working once the member leaves the Account', function () {
    $urls = importSession($this)->assertCreated()->json('data');

    $this->nelbin->members()->detach($this->teammate->id);
    $this->teammate->forceFill(['account_id' => null])->save();

    $this->getJson($urls['profiles'])->assertForbidden()->assertJsonPath('code', 'no_member');
});
