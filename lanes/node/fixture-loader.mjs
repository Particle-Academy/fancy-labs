let parent;
let target;
export function initialize(data) {
  ({parent, target} = data);
}
export async function resolve(specifier, context, nextResolve) {
  const bare = !specifier.startsWith('.') && !specifier.startsWith('/') && !specifier.includes(':');
  return nextResolve(specifier, bare && context.parentURL === target ? {...context, parentURL: parent} : context);
}
