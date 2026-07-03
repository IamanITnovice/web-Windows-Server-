module.exports = {
    apps: [{
        name:        'watchdog-ws',
        script:      'server.js',
        instances:   1,
        autorestart: true,
        watch:       false,
        max_memory_restart: '256M',
        env: {
            NODE_ENV: 'production',
        },
        log_date_format: 'YYYY-MM-DD HH:mm:ss',
    }],
};
