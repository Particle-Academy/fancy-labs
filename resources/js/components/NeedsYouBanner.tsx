import { Link, usePage } from '@inertiajs/react';
import { Badge, Button, Callout } from '@particle-academy/react-fancy';

/**
 * "Needs you?": one plain sentence at the top of every lab page, drawn by the
 * layout, saying either that nothing needs the owner, what he needs to do (with
 * a link to where he does it), or that the lab couldn't check.
 *
 * The answer is the server's (App\Lab\Attention\OwnerAttention), computed from
 * real state on every page load. This only draws it, and it draws "couldn't
 * check" as its own state: a source that failed to read is never shown as
 * "nothing needs you".
 */
export type NeedsYouItem = { kind: string; text: string; href: string };
export type NeedsYou = { state: 'clear' | 'needs' | 'unknown'; sentence: string; items: NeedsYouItem[]; unchecked: string[] };

const KIND_LABEL: Record<string, string> = {
    tests: 'Test approval',
    paid: 'Paid run',
    credentials: 'API key',
    release: 'Release',
    storage: 'Disk space',
    spend: 'Spend alert',
};

export function NeedsYouBanner() {
    const needs = usePage<{ needsYou?: NeedsYou }>().props.needsYou;
    // No prop at all is the same as a check that could not run.
    const state = needs?.state ?? 'unknown';
    const sentence = needs?.sentence ?? "Couldn't check whether anything needs you: the page arrived without the answer.";
    const color = state === 'clear' ? 'green' : state === 'needs' ? 'amber' : 'zinc';

    return (
        <div className="mx-auto max-w-7xl px-6 pt-3" data-testid="needs-you" data-state={state}>
            <Callout color={color} className="text-sm">
                <div className="flex flex-col gap-2">
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge color={color} variant="soft" size="sm">
                            Needs you?
                        </Badge>
                        <span className="font-medium" data-testid="needs-you-sentence">
                            {sentence}
                        </span>
                    </div>
                    {needs && needs.items.length > 0 && (
                        <ul className="space-y-1" data-testid="needs-you-items">
                            {needs.items.map((item, i) => (
                                <li key={`${item.kind}-${item.href}-${i}`} className="flex flex-wrap items-center gap-2" data-kind={item.kind}>
                                    <Badge color="zinc" variant="outline" size="sm">
                                        {KIND_LABEL[item.kind] ?? item.kind}
                                    </Badge>
                                    <span>{item.text.charAt(0).toUpperCase() + item.text.slice(1)}</span>
                                    <Button as={Link} href={item.href} size="sm" variant="ghost" color="violet" id={`needs-you-go-${i}`}>
                                        Go there
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </Callout>
        </div>
    );
}
