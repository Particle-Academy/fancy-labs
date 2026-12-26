export type SiteReservationChargeTotals = { provider_error_usd: number; unknown_usage_usd: number; reading_stopped_usd?: number };

/** Describe settled maximum charges; pending calls remain separate. */
export function siteReservationChargeLines(charges?: SiteReservationChargeTotals | null): string[] {
    if (!charges) return [];
    const lines: string[] = [];
    for (const [amount, reason] of [[charges.provider_error_usd, 'provider error'], [charges.reading_stopped_usd, 'reading stopped'], [charges.unknown_usage_usd, 'usage unavailable']] as const) {
        if (typeof amount === 'number' && Number.isFinite(amount) && amount > 0) {
            lines.push(`Charged at reservation (${reason}): $${amount.toFixed(6)}`);
        }
    }
    return lines;
}
