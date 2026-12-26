/**
 * `kit:Reactions` (one piece of content) and `kit:Comments` (a thread, each
 * comment with its own reactions): react-fancy's ContentReaction, controlled,
 * on the page's reaction store, so the reader and an agent's bridge share state.
 *
 * Each content carries a stable handle, `data-kit-reaction-content="<id>"`, and
 * the control's own id is derived from it (`reaction-<id>`), so its trigger is
 * `reaction-<id>-trigger` and its picker `reaction-<id>-menu`.
 */
import { Card, ContentReaction, Text } from '@particle-academy/react-fancy';
import { reactionStore, useReactionContent, type ReactionMode } from './reactionStore';

export interface ReactionTarget {
    id: string;
    title: string;
    mode: ReactionMode;
    counts?: Record<string, number>;
}

export function KitReaction({ id, title, mode, counts }: ReactionTarget) {
    const value = useReactionContent({ id, title, mode, base: counts ?? {} });
    return (
        <div data-kit-reaction-content={id}>
            <ContentReaction
                id={`reaction-${id}`}
                value={value}
                onChange={(next) => reactionStore.set(id, next)}
                mode={mode}
                counts={reactionStore.counts(id)}
                triggerLabel={`React to ${title}`}
            />
        </div>
    );
}

export interface CommentItem {
    id: string;
    author: string;
    text: string;
    counts?: Record<string, number>;
}

export function KitComments({ items, mode }: { items: CommentItem[]; mode: ReactionMode }) {
    return (
        <ul style={{ display: 'grid', gap: 12, listStyle: 'none', padding: 0, margin: 0 }} aria-label="Comments">
            {items.map((c) => (
                <li key={c.id}>
                    <Card size="sm">
                        <Text as="p" weight="semibold">{c.author}</Text>
                        <Text as="p">{c.text}</Text>
                        <KitReaction id={c.id} title={`${c.author}'s comment`} mode={mode} counts={c.counts} />
                    </Card>
                </li>
            ))}
        </ul>
    );
}
