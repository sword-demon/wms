import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { defineConfig, loadEnv } from 'vite';

// 开发时把 /api 代理到 Laravel，避免跨域；生产环境通过 VITE_API_BASE_URL 指向真实后端地址。
export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), 'VITE_');
    const backendTarget = env.VITE_DEV_PROXY_TARGET || 'http://127.0.0.1:8000';

    return {
        plugins: [react(), tailwindcss()],
        server: {
            port: 5173,
            proxy: {
                '/api': {
                    target: backendTarget,
                    changeOrigin: true,
                },
            },
        },
    };
});
