<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\HasUuid;
use Database\Factories\BlankBillPrintFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of blank bills (owner, 2026-11-30) — bills with no customer on
 * them, for agents who meet a customer not yet in the system. The serial
 * range BL-{serial_year}-{first_number}..{last_number} is printed one per
 * bill. Written by App\Services\BlankBillService.
 */
#[Fillable(['period', 'zone_id', 'branch_id', 'quantity', 'serial_year', 'first_number', 'last_number', 'density', 'price', 'printed_by'])]
#[RouteKey('uuid')]
class BlankBillPrint extends Model
{
    use BelongsToBranch;

    /** @use HasFactory<BlankBillPrintFactory> */
    use HasFactory;

    use HasUuid;

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'serial_year' => 'integer',
            'first_number' => 'integer',
            'last_number' => 'integer',
            'density' => 'integer',
            'price' => 'decimal:2',
        ];
    }

    /**
     * Set by App\Services\BlankBillService: the zone's branch, else the
     * printing user's, else headquarters. BranchScope fences a branch user
     * to their own branch's runs, links included (BelongsToBranch).
     */
    protected function branchParent(): ?string
    {
        return null;
    }

    /** @return BelongsTo<Zone, $this> */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    /** @return BelongsTo<User, $this> */
    public function printer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }

    /** The serial printed on one bill of this run, e.g. BL-2026-000042. */
    public static function serial(int $year, int $number): string
    {
        return sprintf('BL-%04d-%06d', $year, $number);
    }

    public function firstSerial(): string
    {
        return self::serial($this->serial_year, $this->first_number);
    }

    public function lastSerial(): string
    {
        return self::serial($this->serial_year, $this->last_number);
    }
}
