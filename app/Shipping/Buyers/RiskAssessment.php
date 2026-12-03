<?php

namespace App\Shipping\Buyers;

use App\Models\BuyerRiskOverride;

/** One buyer's delivery-risk level for CS (App\Shipping\Buyers\BuyerRisk), with its reasons and the area line. */
final class RiskAssessment
{
    /** @param  list<string>  $reasons */
    public function __construct(
        public readonly ?string $level,
        public readonly array $reasons,
        public readonly ?string $area,
        public readonly ?string $computed,
        public readonly ?BuyerRiskOverride $override = null,
    ) {}

    public function label(): ?string
    {
        return $this->level !== null ? BuyerRisk::LABELS[$this->level] : null;
    }

    public function color(): string
    {
        return BuyerRisk::COLORS[$this->level] ?? 'gray';
    }

    public function high(): bool
    {
        return $this->level === BuyerRisk::HIGH;
    }

    /** Reasons, the admin's correction and the area line, for a tooltip or a details line. */
    public function details(): string
    {
        $lines = $this->reasons;

        if ($this->override !== null) {
            $lines[] = 'Dikoreksi admin'.($this->override->user ? ' ('.$this->override->user->name.')' : '').': '
                .($this->override->level ? BuyerRisk::LABELS[$this->override->level] : 'penilaian dihapus')
                .(filled($this->override->note) ? ' · '.$this->override->note : '');
        }

        if ($this->area !== null) {
            $lines[] = $this->area;
        }

        return implode("\n", $lines);
    }
}
