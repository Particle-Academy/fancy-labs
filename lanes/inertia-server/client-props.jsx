import React from 'react';
import { InfiniteScroll, usePage } from '@inertiajs/react';
import { Page, start } from './app.jsx';

/** The client's own infinite scroll. `manual`, so the driver decides when a page is fetched. */
function Scroll() {
    const { posts } = usePage().props;
    return React.createElement(Page, {},
        React.createElement(InfiniteScroll, { data: 'posts', manual: true, preserveUrl: true, ref: scroll => { window.__lab_scroll = scroll; } },
            posts.data.map(post => React.createElement('p', { key: post.id, 'data-post': post.id }, post.id))));
}

start({ Scroll });
