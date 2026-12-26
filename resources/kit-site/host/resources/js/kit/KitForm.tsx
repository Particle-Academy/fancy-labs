/**
 * `kit:Form`: a form whose fields are DATA. The same spec is validated by the
 * host's FormController, so the browser and the server can never disagree on
 * which fields exist or which are required.
 *
 * Built from react-fancy's fields, fancy-captcha-ui's Captcha when the form
 * asks for one, and Inertia's router for the submit, as any consumer would.
 */
import { useState, type FormEvent } from 'react';
import { router } from '@inertiajs/react';
import { Button, Checkbox, DatePicker, Input, RadioGroup, Select, Textarea } from '@particle-academy/react-fancy';
import { Captcha } from '@particle-academy/fancy-captcha-ui';

export interface FieldSpec {
    name: string;
    label: string;
    type: 'text' | 'email' | 'tel' | 'number' | 'textarea' | 'select' | 'radio' | 'checkbox' | 'date';
    required?: boolean;
    options?: { value: string; label: string }[];
    min?: number;
    max?: number;
}

export interface FormSpec {
    fields: FieldSpec[];
    captcha?: boolean;
    success?: string;
}

export function KitForm({ name, spec, submitLabel, data }: { name: string; spec: FormSpec; submitLabel: string; data: Record<string, unknown> }) {
    const [values, setValues] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const errors = (data.errors ?? {}) as Record<string, string>;
    const set = (key: string, value: string) => setValues((v) => ({ ...v, [key]: value }));

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setProcessing(true);
        router.post(`/forms/${name}`, values, { preserveScroll: true, onFinish: () => setProcessing(false) });
    };

    return (
        <form onSubmit={submit} noValidate data-kit-form={name} style={{ display: 'grid', gap: 16 }}>
            {spec.fields.map((f) => {
                const common = { id: `${name}-${f.name}`, name: f.name, label: f.label, required: f.required, error: errors[f.name] };
                switch (f.type) {
                    case 'textarea':
                        return <Textarea key={f.name} {...common} value={values[f.name] ?? ''} onValueChange={(v) => set(f.name, v)} />;
                    case 'select':
                        return <Select key={f.name} {...common} list={f.options ?? []} placeholder="Choose one" value={values[f.name] ?? ''} onValueChange={(v) => set(f.name, v)} />;
                    case 'radio':
                        return <RadioGroup key={f.name} {...common} list={f.options ?? []} value={values[f.name]} onValueChange={(v) => set(f.name, String(v))} />;
                    case 'checkbox':
                        return <Checkbox key={f.name} {...common} checked={values[f.name] === '1'} onCheckedChange={(c) => set(f.name, c ? '1' : '')} />;
                    case 'date':
                        return <DatePicker key={f.name} {...common} value={values[f.name] ?? ''} onValueChange={(v) => set(f.name, v)} />;
                    default:
                        return (
                            <Input key={f.name} {...common} type={f.type === 'number' ? 'number' : f.type} min={f.min} max={f.max}
                                value={values[f.name] ?? ''} onValueChange={(v) => set(f.name, v)} />
                        );
                }
            })}
            {spec.captcha && data.captcha ? (
                <Captcha config={data.captcha as never} form={{ data: values, setData: set, processing }} id={`${name}-captcha`} />
            ) : null}
            {errors.form ? <p role="alert">{errors.form}</p> : null}
            <div>
                <Button type="submit" disabled={processing}>{submitLabel}</Button>
            </div>
        </form>
    );
}
