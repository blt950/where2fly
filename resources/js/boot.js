// What the page needs before React: Sentry, Bootstrap, the stylesheet, the custom elements.
import './sentry';

import './bootstrap';
import '../sass/app.scss';

import '@u-elements/u-tabs';
import '@u-elements/u-datalist';
import '@u-elements/u-combobox';

import { watchKeyboard } from './keyboard';
import { trackExternalLinks } from './tracking/externalLinks';

watchKeyboard();

trackExternalLinks();
