import "./bootstrap";
import "../css/app.css";
import { createApp, defineAsyncComponent, h } from "vue";
import { createPinia } from 'pinia'
import { resolvePageComponent } from "laravel-vite-plugin/inertia-helpers";
import { route, ZiggyVue } from 'ziggy-js'
import BaseSelect from "./Components/base/BaseSelect.vue";
import BaseInput from "./Components/base/BaseInput.vue";
import CheckboxInput from "./Components/base/CheckboxInput.vue";
import FileInput from "./Components/base/FileInput.vue";
import RadioInput from "./Components/base/RadioInput.vue";
import RangeInput from "./Components/base/RangeInput.vue";
import DataTable from "./Components/tables/DataTable.vue";
import { createInertiaApp, Link, Head, router } from "@inertiajs/vue3";
import { i18nVue } from "laravel-vue-i18n";

const appName =
  window.document.getElementsByTagName("title")[0]?.innerText || "Espaço laboratorial";

// Only what a controller can render: the pieces of a page travel with the page that uses them.
const pages = import.meta.glob(["./Pages/**/*.vue", "!./Pages/**/{partials,Partials}/**"]);

createInertiaApp({
  title: (title) => `${title} - ${appName}`,
  progress: false,
  resolve: (name) => {
    if (!name || typeof name !== 'string') {
      console.error('Inertia tried to resolve an invalid page component.', name);

      return resolvePageComponent(
        './Pages/Error.vue',
        pages,
      );
    }

    return resolvePageComponent(
      `./Pages/${name}.vue`,
      pages,
    )
      .then(async (module) => {
        if (!Object.prototype.hasOwnProperty.call(module.default, 'layout')) {
          module.default.layout = (await import('./Shared/Layouts/Layout.vue')).default;
        }

        return module;
      })
      .catch((error) => {
        console.error(`Failed to resolve Inertia page [${name}].`, error);

        return resolvePageComponent(
          './Pages/Error.vue',
          pages,
        );
      });
  },
  async setup({ el, App, props, plugin }) {
    const ziggyConfig = props.initialPage.props.ziggy
    window.Ziggy = ziggyConfig
    window.route = route

    if (typeof document !== 'undefined') {
      const pending = new Set()
      const progress = document.createElement('progress')
      progress.className = 'pl-navigation-progress'
      progress.setAttribute('aria-label', 'A carregar a página')
      progress.max = 100
      let showProgress

      router.on('start', ({ detail: { visit } }) => {
        if (!visit.showProgress) return
        pending.add(visit)
        if (pending.size === 1) showProgress = setTimeout(() => document.body.append(progress), 250)
      })
      router.on('progress', ({ detail }) => {
        if (pending.size === 1 && Number.isFinite(detail.progress?.percentage)) {
          progress.value = detail.progress.percentage
        }
      })
      router.on('finish', ({ detail: { visit } }) => {
        if (!pending.delete(visit)) return
        progress.removeAttribute('value')
        if (pending.size) return
        clearTimeout(showProgress)
        progress.remove()
      })

      router.on('success', (event) => {
        const brandTheme = document.getElementById('brand-theme')
        const brandCss = event.detail.page.props?.settings?.brand_css

        if (brandTheme && typeof brandCss === 'string' && brandTheme.textContent !== brandCss) {
          brandTheme.textContent = brandCss
        }
      })
    }

    const app = createApp({ render: () => h(App, props) })
      .use(plugin)
      .use(ZiggyVue, ziggyConfig)

    const translations = import.meta.glob("../../lang/*.json");
    await new Promise((ready) => {
      app.use(i18nVue, {
        lang: props.initialPage.props?.language ?? "pt",
        fallbackLang: "pt",
        resolve: async (lang) => translations[`../../lang/${lang}.json`]?.() ?? {},
        onLoad: (locale) => {
          if (locale === "pt") document.documentElement.lang = "pt-AO"
          ready()
        },
      })
    })

    app
      .use(createPinia())
      .component("Link", Link)
      .component("Head", Head)
      .component("DateTimePicker", defineAsyncComponent({
        loader: () => import('./Components/base/DateTimePicker.vue'),
        delay: 0,
        loadingComponent: ({ label }) => h('div', { class: 'ds-field-group', 'aria-busy': true }, [
          label && h('span', { class: 'ds-field-label' }, label),
          h('span', { class: 'ds-field ds-skeleton', 'aria-hidden': true }),
        ]),
      }))
      .component("BaseSelect", BaseSelect)
      .component("BaseInput", BaseInput)
      .component("CheckboxInput", CheckboxInput)
      .component("ColorInput", defineAsyncComponent(() => import('./Components/base/ColorInput.vue')))
      .component("FileInput", FileInput)
      .component("RadioInput", RadioInput)
      .component("RangeInput", RangeInput)
      .component("DataTable", DataTable)
      .mount(el);
  },
});
