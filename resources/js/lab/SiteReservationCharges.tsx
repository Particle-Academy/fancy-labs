import { siteReservationChargeLines, type SiteReservationChargeTotals } from './siteReservationChargeText';

export function SiteReservationCharges({ charges }: { charges?: SiteReservationChargeTotals | null }) {
    const lines = siteReservationChargeLines(charges);
    if (!lines.length) return null;
    return <div className="space-y-1 text-xs text-amber-700 dark:text-amber-300" data-testid="site-reservation-charges">
        {lines.map((line) => <p key={line}>{line}</p>)}
    </div>;
}
