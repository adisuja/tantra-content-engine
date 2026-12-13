<?php

declare(strict_types=1);

namespace App\Tantra\Zernio;

use App\Exceptions\PlatformUnavailableException;
use App\Models\Workspace;

/**
 * tantra: one Zernio profile per Engine workspace, tagged externalId 'tce-<workspace id>' and named after the workspace.
 * Made on the first connect; its id is kept on the workspace (zernio_profile_id). A lost id is found again by externalId,
 * so a retry never makes a second profile.
 */
final class ZernioProfiles
{
    public function __construct(private readonly ZernioClient $zernio) {}

    public static function externalId(Workspace $workspace): string
    {
        return 'tce-'.$workspace->id;
    }

    public function ensure(Workspace $workspace): string
    {
        $stored = (string) $workspace->getAttribute('zernio_profile_id');
        if ($stored !== '') {
            return $stored;
        }

        $externalId = self::externalId($workspace);
        $profile = $this->zernio->profileByExternalId($externalId);

        if ($profile === null) {
            $name = trim((string) $workspace->name) ?: 'Workspace';
            $response = $this->zernio->createProfile($name, $externalId);
            if ($response->status() === 409 && $response->json('code') === 'profile_name_conflict') {
                $response = $this->zernio->createProfile($name.' ('.substr((string) $workspace->id, 0, 8).')', $externalId);
            }
            $profile = $response->successful() ? (array) $response->json('profile') : null;
            if ($profile === null && $response->status() === 409) {
                // Made by a request running at the same time.
                $profile = $this->zernio->profileByExternalId($externalId);
            }
            if ($profile === null && $response->failed()) {
                throw ZernioPublishException::fromApiResponse($response);
            }
        }

        $id = (string) ($profile['_id'] ?? $profile['id'] ?? '');
        if ($id === '') {
            throw new PlatformUnavailableException('Zernio answered without a profile id.');
        }

        $workspace->forceFill(['zernio_profile_id' => $id])->saveQuietly();

        return $id;
    }
}
