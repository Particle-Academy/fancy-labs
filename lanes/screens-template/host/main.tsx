import React from 'react';
import { createRoot } from 'react-dom/client';
import { Screen, registerSchemaComponents } from '@particle-academy/fancy-screens';
import { Chart, Section, Text, renderMarkdown } from '@particle-academy/react-fancy';
import '@particle-academy/react-fancy/styles.css';

registerSchemaComponents({
  Section,
  Text: ({ children }) => <Text data-observed-title>{children}</Text>,
  Markdown: ({ value }) => <div data-observed-markdown dangerouslySetInnerHTML={{ __html: renderMarkdown(value) }} />,
  LineChart: ({ labels, series }) => <div data-observed-chart style={{ width: 600 }}><Chart.Line labels={labels}
    series={series.map(item => ({ ...item, data: item.data.map(value => value === '-' ? null : value) }))}
    curve="linear" height={240} showDots tooltip={false} animate={false} xLabelInterval={1} /></div>,
});

const response = await fetch('/filled.json');
const trees = await response.json();
createRoot(document.getElementById('root')).render(<Screen.System>{['php', 'node'].map(runtime =>
  <article key={runtime} data-runtime={runtime} style={{ width: 660, padding: 20 }}><Screen id={runtime} title={runtime} schema={trees[runtime]} /></article>)}</Screen.System>);
