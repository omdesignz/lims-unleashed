/** @type {import('tailwindcss').Config} */
const defaultTheme = require('tailwindcss/defaultTheme');

// Keep existing utilities and generate their tints from the same five source colours.
function shades(colour) {
  const tint = percent => `color-mix(in srgb, ${colour} ${percent}%, var(--paper))`
  const shade = percent => `color-mix(in srgb, ${colour} ${percent}%, var(--ink))`
  return {
    DEFAULT: colour,
    50: tint(6), 100: tint(12), 200: tint(24), 300: tint(42), 400: tint(68),
    500: colour, 600: shade(92), 700: shade(80), 800: shade(62), 900: shade(36), 950: shade(18),
  }
}

const neutral = Object.fromEntries(
  Object.entries({ 50: 3, 100: 7, 200: 14, 300: 30, 400: 50, 500: 69, 600: 78, 700: 86, 800: 93, 900: 97, 950: 100 })
    .map(([step, opacity]) => [step, `color-mix(in srgb, var(--ink) ${opacity}%, var(--paper))`])
)
const action = shades('var(--action)')
const success = shades('var(--success)')
const critical = shades('var(--critical)')
const caution = shades('color-mix(in srgb, var(--critical) 75%, var(--ink))')

module.exports = {
  important: true,
  darkMode: 'class',
  content: [
    './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
    './storage/framework/views/*.php',
    './resources/views/**/*.blade.php',
    './resources/js/**/*.vue',
    './resources/js/**/*.js',
  ],
  theme: {
    // Plano: zero radius and no shadows anywhere. Utilities keep their names so
    // older screens resolve to the flat language without template edits.
    borderRadius: {
      'none': '0', 'sm': '0', 'DEFAULT': '0', 'md': '0', 'lg': '0', 'xl': '0',
      '2xl': '0', '3xl': '0', '4xl': '0', 'full': '0',
    },
    boxShadow: {
      'none': '0 0 #0000', 'xs': '0 0 #0000', 'sm': '0 0 #0000', 'DEFAULT': '0 0 #0000', 'md': '0 0 #0000', 'lg': '0 0 #0000',
      'xl': '0 0 #0000', '2xl': '0 0 #0000', 'inner': '0 0 #0000', 'soft': '0 0 #0000', 'glow': '0 0 #0000', 'glow-lg': '0 0 #0000', 'inner-soft': '0 0 #0000',
    },
    extend: {
      fontFamily: {
        'sans': ['TASA Orbiter', 'Segoe UI', ...defaultTheme.fontFamily.sans],
        'mono': ['Geist Mono', ...defaultTheme.fontFamily.mono],
      },
      colors: {
        white: 'var(--paper)',
        black: 'var(--ink)',
        primary: Object.fromEntries([50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950]
          .map(step => [step, `rgb(var(--primary-${step}-rgb) / <alpha-value>)`])),
        accent: {
          ...action,
          ...Object.fromEntries([50, 100, 200, 300, 400, 500, 600]
            .map(step => [step, `rgb(var(--accent-${step}-rgb) / <alpha-value>)`])),
        },
        surface: {
          DEFAULT: 'var(--color-surface)',
          dim: 'var(--color-surface-dim)',
          raised: 'var(--color-surface-raised)',
          border: 'var(--color-border)',
        },
        gray: neutral, slate: neutral, zinc: neutral, neutral, stone: neutral,
        info: action, blue: action, sky: action, cyan: action, indigo: action, purple: action, violet: action,
        success, green: success, emerald: success, teal: success, lime: success,
        warning: caution, amber: caution, yellow: caution, orange: caution,
        danger: critical, red: critical, rose: critical, pink: critical, fuchsia: critical,
      },
      fontSize: {
        xs: ['var(--type-caption)', '1rem'],
        sm: ['var(--type-body)', '1.25rem'],
        base: ['var(--type-lead)', '1.5rem'],
        lg: ['var(--type-section)', '1.75rem'],
        xl: ['var(--type-section)', '1.75rem'],
        '2xl': ['var(--type-subtitle)', '2rem'],
        '3xl': ['var(--type-title)', '2.5rem'],
        '4xl': ['var(--type-title)', '2.5rem'],
        '5xl': ['var(--type-display)', '1.08'],
        '6xl': ['var(--type-display)', '1.08'],
      },
      lineHeight: {
        'relaxed': '1.625',
        'loose': '2',
      },
      spacing: {
        '18': '4.5rem',
        '88': '22rem',
        '120': '30rem',
      },
      animation: {
        'fade-in': 'fade-in 200ms ease-out both',
        'fade-in-up': 'fade-in-up 300ms ease-out both',
        'fade-in-down': 'fade-in-down 300ms ease-out both',
        'slide-in-left': 'slide-in-left 300ms ease-out both',
        'slide-in-right': 'slide-in-right 300ms ease-out both',
        'scale-in': 'scale-in 200ms ease-out both',
        'spin-slow': 'spin 3s linear infinite',
        'pulse-subtle': 'pulse-subtle 2s ease-in-out infinite',
      },
      keyframes: {
        'fade-in': {
          from: { opacity: '0' },
          to: { opacity: '1' },
        },
        'fade-in-up': {
          from: { opacity: '0', transform: 'translateY(8px)' },
          to: { opacity: '1', transform: 'translateY(0)' },
        },
        'fade-in-down': {
          from: { opacity: '0', transform: 'translateY(-8px)' },
          to: { opacity: '1', transform: 'translateY(0)' },
        },
        'slide-in-left': {
          from: { opacity: '0', transform: 'translateX(-12px)' },
          to: { opacity: '1', transform: 'translateX(0)' },
        },
        'slide-in-right': {
          from: { opacity: '0', transform: 'translateX(12px)' },
          to: { opacity: '1', transform: 'translateX(0)' },
        },
        'scale-in': {
          from: { opacity: '0', transform: 'scale(0.95)' },
          to: { opacity: '1', transform: 'scale(1)' },
        },
        'pulse-subtle': {
          '0%, 100%': { opacity: '1' },
          '50%': { opacity: '0.7' },
        },
      },
      transitionTimingFunction: {
        'spring': 'cubic-bezier(0.23, 1, 0.32, 1)',
      },
    },
  },
  plugins: [
    require('@tailwindcss/forms'), require('@tailwindcss/typography')
  ],
}
