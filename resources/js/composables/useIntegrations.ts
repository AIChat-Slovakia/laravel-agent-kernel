import { computed } from 'vue';

export interface Tool {
    id: string;
    name: string;
    description: string;
    category: string;
    /** simple-icons SVG viewBox path (24x24) */
    svgPath: string;
    /** Brand hex colour */
    svgColor: string;
    /** Fallback letter when no SVG */
    initial: string;
    creditsPerConnection: number;
    /** Whether this integration is available now or coming soon */
    comingSoon?: boolean;
    /** Direct OAuth URL path for redirect */
    oauthUrl?: string;
    /** Path to brand logo image (preferred over svgPath) */
    imageUrl?: string;
    /** Tailwind bg class for the icon container */
    iconBg?: string;
    /** Auth type: oauth (default), api_key, or shopify_app (OAuth + manual access-token fallback) */
    authType?: 'oauth' | 'api_key' | 'shopify_app';
    /** In-app help article URL shown next to the connect form */
    guideHelpUrl?: string;
}

// Match the dashboard integration list (IntegrationProvider enum order).
// Google Calendar is hidden - it works automatically via Gmail.
const INTEGRATIONS: Tool[] = [
    {
        id: 'shopify',
        name: 'Shopify',
        description: 'Sync products, orders, and inventory in real-time',
        category: 'E-Commerce platforms',
        initial: 'S',
        svgColor: '#7AB55C',
        svgPath: 'M15.337 23.979l7.216-1.561s-2.604-17.613-2.625-17.73c-.018-.116-.114-.192-.211-.192s-1.929-.136-1.929-.136-1.275-1.274-1.439-1.411c-.045-.037-.075-.057-.121-.074l-.914 21.104h.023zM11.71 11.305s-.81-.424-1.774-.424c-1.447 0-1.504.906-1.504 1.141 0 1.232 3.24 1.715 3.24 4.629 0 2.295-1.44 3.76-3.406 3.76-2.354 0-3.54-1.465-3.54-1.465l.646-2.086s1.245 1.066 2.28 1.066c.675 0 .975-.545.975-.932 0-1.619-2.654-1.694-2.654-4.359-.034-2.237 1.571-4.416 4.827-4.416 1.257 0 1.875.361 1.875.361l-.945 2.715-.02.01zM11.17.83c.136 0 .271.038.405.135-.984.465-2.064 1.639-2.508 3.992-.656.213-1.293.405-1.889.578C7.697 3.75 8.951.84 11.17.84V.83zm1.235 2.949v.135c-.754.232-1.583.484-2.394.736.466-1.777 1.333-2.645 2.085-2.971.193.501.309 1.176.309 2.1zm.539-2.234c.694.074 1.141.867 1.429 1.755-.349.114-.735.231-1.158.366v-.252c0-.752-.096-1.371-.271-1.871v.002zm2.992 1.289c-.02 0-.06.021-.078.021s-.289.075-.714.21c-.423-1.233-1.176-2.37-2.508-2.37h-.115C12.135.209 11.669 0 11.265 0 8.159 0 6.675 3.877 6.21 5.846c-1.194.365-2.063.636-2.16.674-.675.213-.694.232-.772.87-.075.462-1.83 14.063-1.83 14.063L15.009 24l.927-21.166z',
        creditsPerConnection: 1000,
        oauthUrl: 'https://admin.shopify.com/apps/selzeeclaw',
        imageUrl: '/images/shopify-bag.svg',
        iconBg: 'bg-white',
        authType: 'shopify_app',
        guideHelpUrl: '/help/connect-shopify',
    },
    {
        id: 'google-analytics',
        name: 'Google Analytics 4',
        description: 'Track visitor behaviour and conversion metrics',
        category: 'Analytics',
        initial: 'G',
        svgColor: '#E37400',
        svgPath: 'M22.84 2.9982v17.9987c.0086 1.6473-1.3197 2.9897-2.967 2.9984a2.9808 2.9808 0 01-.3677-.0208c-1.528-.226-2.6477-1.5558-2.6105-3.1V3.1204c-.0369-1.5458 1.0856-2.8762 2.6157-3.1 1.6361-.1915 3.1178.9796 3.3093 2.6158.014.1201.0208.241.0202.3619zM4.1326 18.0548c-1.6417 0-2.9726 1.331-2.9726 2.9726C1.16 22.6691 2.4909 24 4.1326 24s2.9726-1.3309 2.9726-2.9726-1.331-2.9726-2.9726-2.9726zm7.8728-9.0098c-.0171 0-.0342 0-.0513.0003-1.6495.0904-2.9293 1.474-2.891 3.1256v7.9846c0 2.167.9535 3.4825 2.3505 3.763 1.6118.3266 3.1832-.7152 3.5098-2.327.04-.1974.06-.3983.0593-.5998v-8.9585c.003-1.6474-1.33-2.9852-2.9773-2.9882z',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-google/google-analytics',
        imageUrl: '/images/ga4.png',
        iconBg: 'bg-[#fff7ed]',
    },
    {
        id: 'google-search-console',
        name: 'Google Search Console',
        description: 'Monitor search performance and indexing',
        category: 'Analytics',
        initial: 'G',
        svgColor: '#458CF5',
        svgPath: 'M21.394 12c0 5.187-4.206 9.394-9.394 9.394S2.606 17.187 2.606 12 6.813 2.606 12 2.606 21.394 6.813 21.394 12zM12 0C5.373 0 0 5.373 0 12s5.373 12 12 12 12-5.373 12-12S18.627 0 12 0zm4.151 17.616l-1.163-3.586a3.724 3.724 0 0 0-1.427-1.927l2.145-3.488-5.197 1.864a3.728 3.728 0 0 0-2.382.265L6.964 7.16l1.163 3.586a3.724 3.724 0 0 0 1.427 1.927l-2.145 3.488 5.197-1.864a3.728 3.728 0 0 0 2.382-.265L16.151 17.616zM12 13.269a1.269 1.269 0 1 1 0-2.538 1.269 1.269 0 0 1 0 2.538z',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-google/google-search-console',
        imageUrl: '/images/gsc.webp',
        iconBg: 'bg-[#eff6ff]',
    },
    {
        id: 'google-ads',
        name: 'Google Ads',
        description: 'Monitor campaigns, spend, and performance',
        category: 'Advertising',
        initial: 'G',
        svgColor: '#4285F4',
        svgPath: 'M3.9998 22.9291C1.7908 22.9291 0 21.1383 0 18.9293s1.7908-3.9998 3.9998-3.9998 3.9998 1.7908 3.9998 3.9998-1.7908 3.9998-3.9998 3.9998zm19.4643-6.0004L15.4632 3.072C14.3586 1.1587 11.9121.5028 9.9988 1.6074S7.4295 5.1585 8.5341 7.0718l8.0009 13.8567c1.1046 1.9133 3.5511 2.5679 5.4644 1.4646 1.9134-1.1046 2.568-3.5511 1.4647-5.4644zM7.5137 4.8438L1.5645 15.1484A4.5 4.5 0 0 1 4 14.4297c2.5597-.0075 4.6248 2.1585 4.4941 4.7148l3.2168-5.5723-3.6094-6.25c-.4499-.7793-.6322-1.6394-.5878-2.4784z',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-google/google-ads',
        imageUrl: '/images/google-ads.svg',
        iconBg: 'bg-white',
    },
    {
        id: 'gmail',
        name: 'Gmail',
        description: 'Send and read emails on behalf of your employee',
        category: 'Communication',
        initial: 'G',
        svgColor: '#EA4335',
        svgPath: 'M24 5.457v13.909c0 .904-.732 1.636-1.636 1.636h-3.819V11.73L12 16.64l-6.545-4.91v9.273H1.636A1.636 1.636 0 0 1 0 19.366V5.457c0-2.023 2.309-3.178 3.927-1.964L5.455 4.64 12 9.548l6.545-4.91 1.528-1.145C21.69 2.28 24 3.434 24 5.457z',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-google/gmail',
        iconBg: 'bg-[#fef2f2]',
    },
    {
        id: 'outlook',
        name: 'Outlook',
        description: 'Send and read emails on behalf of your employee',
        category: 'Communication',
        initial: 'O',
        svgColor: '#0078D4',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-outlook',
        imageUrl: '/images/outlook.svg',
        iconBg: 'bg-[#eff6ff]',
    },
    {
        id: 'klaviyo',
        name: 'Klaviyo',
        description: 'Email and SMS marketing automation',
        category: 'Marketing',
        initial: 'K',
        svgColor: '#222222',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-klaviyo',
        imageUrl: '/images/klaviyo.webp',
        iconBg: 'bg-[#f0fdfa]',
    },
    {
        id: 'notion',
        name: 'Notion',
        description: 'Read, search, and write across your Notion workspace',
        category: 'Productivity',
        initial: 'N',
        svgColor: '#000000',
        svgPath: 'M4.459 4.208c.746.606 1.026.56 2.428.466l13.215-.793c.28 0 .047-.28-.046-.326L17.86 1.968c-.42-.326-.981-.7-2.055-.607L3.01 2.295c-.466.046-.56.28-.374.466zm.793 3.08v13.904c0 .747.373 1.027 1.214.98l14.523-.84c.841-.046.935-.56.935-1.167V6.354c0-.606-.233-.933-.748-.887l-15.177.887c-.56.047-.747.327-.747.933zm14.337.745c.093.42 0 .84-.42.888l-.7.14v10.264c-.608.327-1.168.514-1.635.514-.748 0-.935-.234-1.495-.933l-4.577-7.186v6.952L12.21 19s0 .84-1.168.84l-3.222.186c-.093-.186 0-.653.327-.746l.84-.233V9.854L7.822 9.76c-.094-.42.14-1.026.793-1.073l3.456-.233 4.764 7.279v-6.44l-1.215-.139c-.093-.514.28-.887.747-.933zM1.936 1.035l13.31-.98c1.634-.14 2.055-.047 3.082.7l4.249 2.986c.7.513.934.653.934 1.213v16.378c0 1.026-.374 1.634-1.68 1.726l-15.458.934c-.98.047-1.448-.093-1.962-.747l-3.129-4.06c-.56-.747-.793-1.306-.793-1.96V2.667c0-.839.374-1.54 1.447-1.632z',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-notion',
        imageUrl: '/images/notion.svg',
        iconBg: 'bg-[#f5f5f4]',
        authType: 'oauth',
        guideHelpUrl: '/help/connect-notion',
    },
    {
        id: 'google-sheets',
        name: 'Google Sheets',
        description: 'Mirror records to spreadsheets and read your data',
        category: 'Productivity',
        initial: 'G',
        svgColor: '#0F9D58',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-google/google-sheets',
        imageUrl: '/images/google-sheets.svg',
        iconBg: 'bg-white',
        authType: 'oauth',
    },
    {
        id: 'clickup',
        name: 'ClickUp',
        description: 'Tasks, docs, and project tracking',
        category: 'Productivity',
        initial: 'C',
        svgColor: '#7B68EE',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-clickup',
        imageUrl: '/images/clickup.svg',
        iconBg: 'bg-[#f5f3ff]',
        authType: 'oauth',
        guideHelpUrl: '/help/connect-clickup',
    },
    {
        id: 'asana',
        name: 'Asana',
        description: 'Plan, organize, and track team work',
        category: 'Productivity',
        initial: 'A',
        svgColor: '#F06A6A',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-asana',
        imageUrl: '/images/asana.svg',
        iconBg: 'bg-[#fef2f2]',
        authType: 'oauth',
        guideHelpUrl: '/help/connect-asana',
    },
    {
        id: 'monday',
        name: 'Monday.com',
        description: 'Work OS for projects and workflows',
        category: 'Productivity',
        initial: 'M',
        svgColor: '#FF3D57',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-monday',
        imageUrl: '/images/monday.svg',
        iconBg: 'bg-[#fff1f2]',
        authType: 'oauth',
    },
    {
        id: 'trello',
        name: 'Trello',
        description: 'Kanban boards for visual task management',
        category: 'Productivity',
        initial: 'T',
        svgColor: '#0052CC',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-trello',
        imageUrl: '/images/trello.svg',
        iconBg: 'bg-[#eff6ff]',
        authType: 'oauth',
    },
    {
        id: 'sharepoint',
        name: 'SharePoint',
        description: 'Browse sites and document libraries, search and upload files, read and update lists',
        category: 'Productivity',
        initial: 'S',
        svgColor: '#038387',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-sharepoint',
        imageUrl: '/images/sharepoint.svg',
        iconBg: 'bg-[#effdfd]',
        authType: 'oauth',
    },
    {
        id: 'judgeme',
        name: 'Judge.me',
        description: 'Product reviews and ratings',
        category: 'Reviews',
        initial: 'J',
        svgColor: '#6F2DA8',
        svgPath: '',
        creditsPerConnection: 1000,
        imageUrl: '/images/judge-me.webp',
        iconBg: 'bg-[#fffbeb]',
        authType: 'api_key',
        guideHelpUrl: '/help/connect-judgeme',
    },
    {
        id: 'meta-ads',
        name: 'Meta Ads',
        description: 'Track Facebook and Instagram ad campaigns',
        category: 'Advertising',
        initial: 'M',
        svgColor: '#0467DF',
        svgPath: 'M6.915 4.03c-1.968 0-3.683 1.28-4.871 3.113C.704 9.208 0 11.883 0 14.449c0 .706.07 1.369.21 1.973a6.624 6.624 0 0 0 .265.86 5.297 5.297 0 0 0 .371.761c.696 1.159 1.818 1.927 3.593 1.927 1.497 0 2.633-.671 3.965-2.444.76-1.012 1.144-1.626 2.663-4.32l.756-1.339.186-.325c.061.1.121.196.183.3l2.152 3.595c.724 1.21 1.665 2.556 2.47 3.314 1.046.987 1.992 1.22 3.06 1.22 1.075 0 1.876-.355 2.455-.843a3.743 3.743 0 0 0 .81-.973c.542-.939.861-2.127.861-3.745 0-2.72-.681-5.357-2.084-7.45-1.282-1.912-2.957-2.93-4.716-2.93-1.047 0-2.088.467-3.053 1.308-.652.57-1.257 1.29-1.82 2.05-.69-.875-1.335-1.547-1.958-2.056-1.182-.966-2.315-1.303-3.454-1.303zm10.16 2.053c1.147 0 2.188.758 2.992 1.999 1.132 1.748 1.647 4.195 1.647 6.4 0 1.548-.368 2.9-1.839 2.9-.58 0-1.027-.23-1.664-1.004-.496-.601-1.343-1.878-2.832-4.358l-.617-1.028a44.908 44.908 0 0 0-1.255-1.98c.07-.109.141-.224.211-.327 1.12-1.667 2.118-2.602 3.358-2.602zm-10.201.553c1.265 0 2.058.791 2.675 1.446.307.327.737.871 1.234 1.579l-1.02 1.566c-.757 1.163-1.882 3.017-2.837 4.338-1.191 1.649-1.81 1.817-2.486 1.817-.524 0-1.038-.237-1.383-.794-.263-.426-.464-1.13-.464-2.046 0-2.221.63-4.535 1.66-6.088.454-.687.964-1.226 1.533-1.533a2.264 2.264 0 0 1 1.088-.285z',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-meta',
        imageUrl: '/images/meta.svg',
        iconBg: 'bg-[#eff6ff]',
    },
    {
        id: 'tiktok-ads',
        name: 'TikTok Ads',
        description: 'Monitor TikTok ad campaigns and performance',
        category: 'Advertising',
        initial: 'T',
        svgColor: '#000000',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-tiktok',
        imageUrl: '/images/tiktok.svg',
        iconBg: 'bg-white',
    },
    {
        id: 'pinterest',
        name: 'Pinterest',
        description: 'Pinterest ads, trends, and creative inspiration',
        category: 'Advertising',
        initial: 'P',
        svgColor: '#E60023',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-pinterest',
        imageUrl: '/images/pinterest.svg',
        iconBg: 'bg-[#ffe8e8]',
    },
    {
        id: 'bing-ads',
        name: 'Bing Ads',
        description: 'Microsoft Advertising - paid-search campaigns and keywords',
        category: 'Advertising',
        initial: 'B',
        svgColor: '#0078D4',
        svgPath: '',
        creditsPerConnection: 1000,
        oauthUrl: '/onboarding/install-bing',
        imageUrl: '/images/bing.svg',
        iconBg: 'bg-white',
    },
];

// Maps backend IntegrationProvider enum values to the frontend tool ids above.
// Lives here (not in StepIntegrations.vue) so any consumer needing branded
// icons for a connected integration can resolve them the same way.
const PROVIDER_TO_TOOL_ID: Record<string, string> = {
    shopify: 'shopify',
    meta_ads: 'meta-ads',
    tiktok_ads: 'tiktok-ads',
    google_ads: 'google-ads',
    ga4: 'google-analytics',
    google_search_console: 'google-search-console',
    gmail: 'gmail',
    outlook: 'outlook',
    klaviyo: 'klaviyo',
    notion: 'notion',
    google_sheets: 'google-sheets',
    clickup: 'clickup',
    asana: 'asana',
    monday: 'monday',
    trello: 'trello',
    sharepoint: 'sharepoint',
    pinterest: 'pinterest',
    bing_ads: 'bing-ads',
    judgeme: 'judgeme',
};

export function lookupTool(providerValue: string): Tool | undefined {
    const id = PROVIDER_TO_TOOL_ID[providerValue];
    if (!id) return undefined;
    return INTEGRATIONS.find(t => t.id === id);
}

// Display order for the category sections shown in onboarding + the dashboard.
// Categories not listed here fall to the end, sorted alphabetically.
export const CATEGORY_ORDER = [
    'Advertising',
    'Productivity',
    'Reviews',
    'Communication',
    'E-Commerce platforms',
];

export interface CategoryGroup<T> {
    category: string;
    items: T[];
}

// Buckets a list into category sections in CATEGORY_ORDER. Insertion order is
// preserved within each group, so any prior sort (e.g. the onboarding toolOrder)
// still controls ordering inside a category. `getCategory` lets callers resolve
// the category from whatever shape their items have (Tool, provider row, etc.).
export function groupByCategory<T>(items: T[], getCategory: (item: T) => string): CategoryGroup<T>[] {
    const groups = new Map<string, T[]>();
    for (const item of items) {
        const category = getCategory(item) || 'Other';
        if (!groups.has(category)) groups.set(category, []);
        groups.get(category)!.push(item);
    }
    return Array.from(groups.entries())
        .sort(([a], [b]) => {
            const ai = CATEGORY_ORDER.indexOf(a);
            const bi = CATEGORY_ORDER.indexOf(b);
            if (ai === -1 && bi === -1) return a.localeCompare(b);
            if (ai === -1) return 1;
            if (bi === -1) return -1;
            return ai - bi;
        })
        .map(([category, items]) => ({ category, items }));
}

export function useIntegrations() {
    const tools = computed(() => INTEGRATIONS);

    const categories = computed(() => Array.from(new Set(INTEGRATIONS.map(t => t.category))).sort());

    return { tools, categories };
}
