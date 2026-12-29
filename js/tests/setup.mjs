// The page's state classes under plain Node: our own imports carry no extension,
// and Flarum is a stand-in whose requests the test answers and counts.
import { register } from 'node:module';

const hooks = `
export async function resolve(specifier, context, next) {
  if (specifier === 'flarum/forum/app') return { url: 'data:text/javascript,export default globalThis.app', shortCircuit: true };
  if (specifier.startsWith('.') && !/\\.[a-z]+$/.test(specifier)) return next(specifier + '.ts', context);
  return next(specifier, context);
}`;

register('data:text/javascript,' + encodeURIComponent(hooks));

globalThis.m = { redraw() {} };
globalThis.app = {
  forum: { attribute: (key) => ({ apiUrl: '/api', picksCanMakePicks: true })[key] },
  session: { user: {} },
};
