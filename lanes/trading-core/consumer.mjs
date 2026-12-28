// Resolve through the installed package's public ESM export, as a consumer does.
export * from '@particle-academy/fancy-trading';
export const loadedModule = import.meta.resolve('@particle-academy/fancy-trading');
