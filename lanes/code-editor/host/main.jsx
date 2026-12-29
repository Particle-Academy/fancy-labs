import React, {useState} from 'react';
import {createRoot} from 'react-dom/client';
import {CodeEditor} from '@particle-academy/fancy-code';
import './styles.css';

const root = createRoot(document.getElementById('app'));
let generation = 0;
function App({text, wrap, height, stamp}) {
  const [value, setValue] = useState(text);
  return <div data-editor-generation={stamp}><CodeEditor value={value} onChange={setValue} language="plaintext" wordWrap={wrap} maxHeight={height} tabSize={2}><CodeEditor.Panel /></CodeEditor></div>;
}
window.__editor = {open({text, wrap = false, height = 400}) {
  const stamp = ++generation;
  root.render(<App key={stamp} text={text} wrap={wrap} height={height} stamp={stamp} />);
  return stamp;
}};

