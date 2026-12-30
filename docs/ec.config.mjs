import { defineEcConfig } from 'astro-expressive-code'
import { pluginCollapsibleSections } from '@expressive-code/plugin-collapsible-sections'
import { changes, cypherGrammar, embeddedLanguages, exprGrammar, hints, schemaLinks, translateNo } from './src/plugins/expressiveCode/index.ts'

export default defineEcConfig({
    themes: ['min-dark', 'min-light'],
    useDarkModeMediaQuery: true,
    // variables of a shell are filled in, like `$parameters` of Cypher; the themes do not tell them from other text
    customizeTheme: (theme) => {
        theme.settings.push({
            scope: ['punctuation.definition.variable.shell', 'variable.other.normal.shell', 'variable.other.bracket.shell', 'variable.other.assignment.shell'],
            settings: { foreground: theme.type === 'dark' ? '#79b8ff' : '#a35200' },
        })
        return theme
    },
    defaultProps: {
        frame: 'none',
        collapseStyle: 'collapsible-start',
    },
    plugins: [pluginCollapsibleSections(), embeddedLanguages(), hints(), schemaLinks(), changes(), translateNo()],
    // Cypher replaces the grammar of Shiki, Expr is missing there
    shiki: { langs: [cypherGrammar, exprGrammar] },
    styleOverrides: {
        // per theme: a single value applied the light colors to the dark theme as well (light bar, dark text)
        collapsibleSections: {
            closedBackgroundColor: ({ theme }) => (theme.type === 'dark' ? '#27272a' : '#e4e4e7'),
            closedTextColor: ({ theme }) => (theme.type === 'dark' ? '#d4d4d8' : '#3f3f46'),
            openBackgroundColorCollapsible: ({ theme }) => (theme.type === 'dark' ? '#18181b' : '#f4f4f5'),
        },
    },
})
