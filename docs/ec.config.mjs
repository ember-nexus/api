import { defineEcConfig } from 'astro-expressive-code'
import { pluginCollapsibleSections } from '@expressive-code/plugin-collapsible-sections'
import { schemaLinks, translateNo } from './src/plugins/expressiveCode/index.ts'

export default defineEcConfig({
    themes: ['min-dark', 'min-light'],
    useDarkModeMediaQuery: true,
    defaultProps: {
        frame: 'none',
        collapseStyle: 'collapsible-start',
    },
    plugins: [pluginCollapsibleSections(), schemaLinks(), translateNo()],
    styleOverrides: {
        // per theme: a single value applied the light colors to the dark theme as well (light bar, dark text)
        collapsibleSections: {
            closedBackgroundColor: ({ theme }) => (theme.type === 'dark' ? '#27272a' : '#e4e4e7'),
            closedTextColor: ({ theme }) => (theme.type === 'dark' ? '#d4d4d8' : '#3f3f46'),
            openBackgroundColorCollapsible: ({ theme }) => (theme.type === 'dark' ? '#18181b' : '#f4f4f5'),
        },
    },
})
