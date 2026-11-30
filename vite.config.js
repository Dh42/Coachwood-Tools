import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/admin-tools.js', 'resources/js/tools/team-app-stats.js', 'resources/js/tools/asp-tracker.js', 'resources/js/tools/team-sponsorship.js', 'resources/js/tools/team-sponsorship-stats.js', 'resources/js/tools/listings.js', 'resources/js/tools/image-manager.js', 'resources/js/tools/po-checker.js', 'resources/js/tools/po-classification.js', 'resources/js/tools/po-stats.js', 'resources/js/tools/net-realized-price.js', 'resources/js/tools/ppm-monitor.js', 'resources/js/tools/deal-funding.js', 'resources/js/tools/geo-sales.js', 'resources/js/tools/amazon-sales-tracking.js', 'resources/js/tools/po-forecasting.js', 'resources/js/tools/marketplace-forecast.js', 'resources/js/tools/stock-forecast.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
