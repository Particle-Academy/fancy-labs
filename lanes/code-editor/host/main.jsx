import React, {useState} from 'react';
import {createRoot} from 'react-dom/client';
import {CodeEditor} from '@particle-academy/fancy-code';
import './styles.css';

const root = createRoot(document.getElementById('app'));
let generation = 0;
function App({text, wrap}) {
  const [value, setValue] = useState(text);
  return <CodeEditor value={value} onChange={setValue} language="plaintext" wordWrap={wrap} maxHeight={400} tabSize={2}><CodeEditor.Panel /></CodeEditor>;
}
window.__editor = {open({text, wrap = false}) {
  root.render(<App key={++generation} text={text} wrap={wrap} />);
}};

