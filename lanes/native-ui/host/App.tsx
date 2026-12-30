import { useState } from 'react';
import { View } from 'react-native';
import { Button, Card, Input, List, Sheet, Text, Textarea, ThemeProvider } from '@particle-academy/react-native-fancy';

export default function App() {
  const [mode, setMode] = useState<'light' | 'dark'>('light');
  const [name, setName] = useState('Example');
  const [notes, setNotes] = useState('A local example');
  const [selected, setSelected] = useState<string | null>(null);
  const [open, setOpen] = useState(false);
  return <ThemeProvider mode={mode}>
    <View style={{ flex: 1, padding: 24 }}>
      <Card><Card.Header heading="Native consumer" /><Card.Body>
        <Text>Native consumer</Text>
        <Input label="Name" value={name} onChange={setName} />
        <Textarea label="Notes" value={notes} onChange={setNotes} />
        <Button onPress={() => setMode(mode === 'light' ? 'dark' : 'light')}>Change theme</Button>
        <Button onPress={() => setOpen(true)}>Open details</Button>
      </Card.Body></Card>
      <List items={[{ id: 'one', title: 'First' }, { id: 'two', title: 'Second' }]} value={selected} onChange={setSelected} />
      <Sheet open={open} onOpenChange={setOpen}><Sheet.Header>Details</Sheet.Header><Sheet.Body>Local details</Sheet.Body></Sheet>
    </View>
  </ThemeProvider>;
}
