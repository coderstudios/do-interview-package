<?php

namespace CoderStudios\DoInterview\Models;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Research\ResearchPack;
use Illuminate\Database\Eloquent\Model;

/**
 * A stored research pack: what was found on the web about one organisation and role, for one kind
 * of interview. It is made without a CV, an advert or anything else about a person, so one pack
 * serves everyone who asks about the same job until it expires.
 *
 * The organisation and the role are not stored as typed. `key` is a hash of them, evened out for
 * case and spacing, which is all a lookup needs.
 *
 * @property int $id
 * @property string $key
 * @property string $scenario
 * @property array<string, mixed> $pack
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable $created_at
 */
final class CachedResearch extends Model
{
    protected $table = 'iv_research_packs';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pack' => 'array',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The same organisation, role and kind of interview give the same key however they were typed:
     * "Acme  Ltd" and "acme ltd" are one.
     */
    public static function keyFor(string $organisation, string $role, string $scenario): string
    {
        $even = fn (string $text): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));

        return hash('sha256', implode("\n", [$even($organisation), $even($role), $even($scenario)]));
    }

    public function researchPack(): ResearchPack
    {
        return ResearchPack::fromArray($this->pack);
    }
}
