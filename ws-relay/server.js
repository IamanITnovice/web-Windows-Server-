'use strict';

require('dotenv').config();
const http    = require('http');
const { URL } = require('url');
const { WebSocketServer, WebSocket } = require('ws');
const { verifyToken } = require('./auth');

const PORT = parseInt(process.env.WS_PORT || '8765', 10);

// ── 状态即时上报 ────────────────────────────────────────
// agent 的 /cmd 通道一建立/断开，立刻通知 WordPress，避免"下线两分钟才显示离线"
const SERVER_URL = process.env.SERVER_URL || '';
const API_KEY    = process.env.API_KEY || '';
const nodeHttp   = require('http');
const nodeHttps  = require('https');

function notifyServer(hostId, event) {
    if (!SERVER_URL || !API_KEY) return;
    let u;
    try { u = new URL(SERVER_URL.replace(/\/$/, '') + '/relay_event'); } catch (_) { return; }
    const body = JSON.stringify({ host_id: hostId, event });
    const lib  = u.protocol === 'https:' ? nodeHttps : nodeHttp;
    const req  = lib.request({
        hostname: u.hostname,
        port: u.port || (u.protocol === 'https:' ? 443 : 80),
        path: u.pathname + u.search,
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Content-Length': Buffer.byteLength(body),
            'X-WatchDog-Key': API_KEY
        },
        timeout: 4000
    }, (res) => { res.resume(); });
    req.on('error', () => {});
    req.on('timeout', () => { try { req.destroy(); } catch (_) {} });
    req.write(body);
    req.end();
}

// ── 连接注册表 ──────────────────────────────────────────

// 客户端（Windows Agent）连接
// key: host_id → { cmdWs, screenWs, cameraWs, audioWs, hiddenWs }
const agentConnections = new Map();

// 浏览器（管理员）连接
// screen:  host_id → Set<WebSocket>
const screenViewers = new Map();

// camera:  host_id → Set<WebSocket>
const cameraViewers = new Map();
// audio:   host_id → Set<WebSocket>
const audioViewers  = new Map();
// hidden desktop: host_id → Set<WebSocket>
const hiddenViewers = new Map();
// shell:   session_id → { browserWs, agentWs }
const shellSessions = new Map();

// ── HTTP 服务（健康检查） ───────────────────────────────

const httpServer = http.createServer((req, res) => {
    // 支持 /ping 路径用于接口自检
    if (req.url === '/ping') {
        res.writeHead(200, { 'Content-Type': 'text/plain' });
        res.end('pong');
        return;
    }
    if (req.url === '/health') {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({
            status: 'ok',
            agents:  agentConnections.size,
            viewers: [...screenViewers.values()].reduce((a, s) => a + s.size, 0),
        }));
    } else {
        res.writeHead(404);
        res.end();
    }
});

// ── WebSocket 服务 ─────────────────────────────────────

const wss = new WebSocketServer({ server: httpServer });

wss.on('connection', (ws, req) => {
    const url       = new URL(req.url, `ws://localhost:${PORT}`);
    const path      = url.pathname;
    const token     = url.searchParams.get('token') || '';
    const hostId    = parseInt(url.searchParams.get('host_id') || '0', 10);
    const role      = url.searchParams.get('role') || '';     // 'agent' | 'browser'
    const sessionId = url.searchParams.get('session') || 'default';
    const shellType = url.searchParams.get('shell') || 'powershell';

    // /ping 不需要认证，直接响应（用于接口自检）
    if (path === '/ping') {
        ws.send('pong');
        ws.close();
        return;
    }

    // 验证 token（agent 角色用 API Key 认证，免 token；浏览器必须有 token）
    if (role !== 'agent') {
        const verified = verifyToken(token);
        if (!verified || verified !== hostId) {
            ws.close(4001, 'Invalid token');
            return;
        }
    }

    const deviceIdx = parseInt(url.searchParams.get('device_idx') || '0', 10);

    if (path === '/screen') {
        handleScreen(ws, hostId, role);
    } else if (path === '/shell') {
        handleShell(ws, hostId, role, sessionId, shellType);
    } else if (path === '/cmd') {
        handleCmd(ws, hostId);
    } else if (path === '/camera') {
        handleCamera(ws, hostId, role, deviceIdx);
    } else if (path === '/audio') {
        handleAudio(ws, hostId, role, deviceIdx);
    } else if (path === '/hidden') {
        handleHidden(ws, hostId, role);
    } else {
        ws.close(4004, 'Unknown path');
    }
});

// ── /screen 处理 ───────────────────────────────────────

function handleScreen(ws, hostId, role) {
    if (role === 'agent') {
        // 客户端上报屏幕帧
        if (!agentConnections.has(hostId)) agentConnections.set(hostId, {});
        agentConnections.get(hostId).screenWs = ws;

        ws.on('message', (data) => {
            const viewers = screenViewers.get(hostId);
            if (!viewers) return;
            // 判断是 JPEG 二进制帧还是 JSON 文本响应（如 list_dir_result）
            const isBinary = Buffer.isBuffer(data) && data.length > 0 && data[0] !== 0x7B; // 0x7B = '{'
            for (const v of viewers) {
                if (v.readyState === WebSocket.OPEN) {
                    v.send(data, { binary: isBinary });
                }
            }
        });

        ws.on('close', () => {
            const conn = agentConnections.get(hostId);
            if (conn) conn.screenWs = null;
            // 通知观看者
            notifyViewers(hostId, JSON.stringify({ type: 'agent_disconnected' }));
        });

        console.log(`[screen] agent connected host_id=${hostId}`);

    } else {
        // 浏览器观看者
        if (!screenViewers.has(hostId)) screenViewers.set(hostId, new Set());
        screenViewers.get(hostId).add(ws);

        // 通知客户端有人在看（触发客户端激活屏幕流）
        const conn = agentConnections.get(hostId);
        if (conn?.cmdWs?.readyState === WebSocket.OPEN) {
            conn.cmdWs.send(JSON.stringify({ type: 'screen_request' }));
        }

        // 浏览器发来的控制指令（鼠标/键盘）→ 转发给 agent，必须以 text frame 发送
        // ws 库收到的消息是 Buffer，直接 send(Buffer) 会变成 binary frame，
        // Python websockets 收到 binary 后 isinstance(msg, str) 为 False，导致控制失效。
        ws.on('message', (data) => {
            const agent = agentConnections.get(hostId);
            if (agent?.screenWs?.readyState === WebSocket.OPEN) {
                const text = Buffer.isBuffer(data) ? data.toString('utf8') : String(data);
                agent.screenWs.send(text);  // text frame，Python 侧收到 str 类型
            }
        });

        ws.on('close', () => {
            const viewers = screenViewers.get(hostId);
            if (viewers) {
                viewers.delete(ws);
                if (viewers.size === 0) {
                    screenViewers.delete(hostId);
                    // 通知客户端没人看了
                    const c = agentConnections.get(hostId);
                    if (c?.cmdWs?.readyState === WebSocket.OPEN) {
                        c.cmdWs.send(JSON.stringify({ type: 'screen_stop' }));  // client ignores unknown types safely
                    }
                }
            }
        });

        console.log(`[screen] browser viewer connected host_id=${hostId}`);
    }
}

// ── /shell 处理 ────────────────────────────────────────

function handleShell(ws, hostId, role, sessionId, shellType) {
    const key = `${hostId}:${sessionId}`;

    if (role === 'agent') {
        // 客户端 shell 流
        const session = shellSessions.get(key) || {};
        session.agentWs = ws;
        shellSessions.set(key, session);

        ws.on('message', (data) => {
            // output from PowerShell → forward to browser (UTF-8 透传，支持中文)
            const session = shellSessions.get(key);
            if (session?.browserWs?.readyState === WebSocket.OPEN) {
                // 以 Buffer 形式接收，转为 UTF-8 字符串后发送
                const text = Buffer.isBuffer(data) ? data.toString('utf8') : data.toString();
                session.browserWs.send(text);
            }
        });

        ws.on('close', () => {
            const s = shellSessions.get(key);
            if (s) { s.agentWs = null; }
        });

    } else {
        // 浏览器 shell
        const session = shellSessions.get(key) || {};
        session.browserWs = ws;
        shellSessions.set(key, session);

        ws.on('message', (data) => {
            // input from browser → forward to agent (UTF-8)
            const s = shellSessions.get(key);
            if (s?.agentWs?.readyState === WebSocket.OPEN) {
                const text = Buffer.isBuffer(data) ? data.toString('utf8') : data.toString();
                s.agentWs.send(text);
            }
        });

        ws.on('close', () => {
            const s = shellSessions.get(key);
            if (s) s.browserWs = null;
        });

        // 通知客户端建立 shell 连接
        const conn = agentConnections.get(hostId);
        if (conn?.cmdWs?.readyState === WebSocket.OPEN) {
            conn.cmdWs.send(JSON.stringify({
                type:       'shell_request',
                session_id: sessionId,
                shell_type: shellType || 'powershell',
            }));
        }

        console.log(`[shell] browser connected host_id=${hostId} session=${sessionId}`);
    }
}

// ── /cmd 处理 ──────────────────────────────────────────

function handleCmd(ws, hostId) {
    if (!agentConnections.has(hostId)) agentConnections.set(hostId, {});
    agentConnections.get(hostId).cmdWs = ws;

    ws.on('message', (data) => {
        // 客户端发来的 ack 或状态更新，目前记录日志
        try {
            const msg = JSON.parse(data.toString());
            console.log(`[cmd] agent ack host_id=${hostId}`, msg.type);
        } catch (_) {}
    });

    ws.on('close', () => {
        const conn = agentConnections.get(hostId);
        if (conn) conn.cmdWs = null;
        console.log(`[cmd] agent disconnected host_id=${hostId}`);
        notifyServer(hostId, 'offline');
    });

    ws.on('error', (err) => console.error(`[cmd] agent error host_id=${hostId}`, err));

    console.log(`[cmd] agent connected host_id=${hostId}`);
    notifyServer(hostId, 'online');
}

// ── /camera 处理 ───────────────────────────────────────

function handleCamera(ws, hostId, role, deviceIdx) {
    if (role === 'agent') {
        // Agent 推流连接
        if (!agentConnections.has(hostId)) agentConnections.set(hostId, {});
        agentConnections.get(hostId).cameraWs = ws;

        ws.on('message', (data) => {
            const viewers = cameraViewers.get(hostId);
            if (!viewers) return;
            for (const v of viewers) {
                if (v.readyState === WebSocket.OPEN) {
                    v.send(data, { binary: true });
                }
            }
        });

        ws.on('close', () => {
            const conn = agentConnections.get(hostId);
            if (conn) conn.cameraWs = null;
            // 通知所有观看者摄像头已断开
            const viewers = cameraViewers.get(hostId);
            if (viewers) {
                for (const v of viewers) {
                    if (v.readyState === WebSocket.OPEN) {
                        v.close(1001, 'agent disconnected');
                    }
                }
                cameraViewers.delete(hostId);
            }
        });

        console.log(`[camera] agent connected host_id=${hostId}`);

    } else {
        // 浏览器观看者
        if (!cameraViewers.has(hostId)) cameraViewers.set(hostId, new Set());
        cameraViewers.get(hostId).add(ws);

        // 如果是第一个观看者，通知 agent 开始推流
        if (cameraViewers.get(hostId).size === 1) {
            const conn = agentConnections.get(hostId);
            if (conn?.cmdWs?.readyState === WebSocket.OPEN) {
                conn.cmdWs.send(JSON.stringify({ type: 'camera_start', device_idx: deviceIdx }));
                console.log(`[camera] sent camera_start to agent host_id=${hostId} device_idx=${deviceIdx}`);
            } else {
                console.warn(`[camera] no cmd agent for host_id=${hostId}`);
            }
        }

        ws.on('close', () => {
            const viewers = cameraViewers.get(hostId);
            if (viewers) {
                viewers.delete(ws);
                if (viewers.size === 0) {
                    cameraViewers.delete(hostId);
                    // 通知 agent 停止推流
                    const conn = agentConnections.get(hostId);
                    if (conn?.cmdWs?.readyState === WebSocket.OPEN) {
                        conn.cmdWs.send(JSON.stringify({ type: 'camera_stop' }));
                    }
                    // 断开摄像头 agent ws
                    if (conn?.cameraWs?.readyState === WebSocket.OPEN) {
                        conn.cameraWs.close();
                    }
                }
            }
        });

        console.log(`[camera] browser viewer connected host_id=${hostId} device_idx=${deviceIdx}`);
    }
}

// ── /audio 处理 ────────────────────────────────────────

function handleAudio(ws, hostId, role, deviceIdx) {
    if (role === 'agent') {
        // Agent 推流连接
        if (!agentConnections.has(hostId)) agentConnections.set(hostId, {});
        agentConnections.get(hostId).audioWs = ws;

        ws.on('message', (data) => {
            const viewers = audioViewers.get(hostId);
            if (!viewers) return;
            for (const v of viewers) {
                if (v.readyState === WebSocket.OPEN) {
                    v.send(data, { binary: true });
                }
            }
        });

        ws.on('close', () => {
            const conn = agentConnections.get(hostId);
            if (conn) conn.audioWs = null;
            const viewers = audioViewers.get(hostId);
            if (viewers) {
                for (const v of viewers) {
                    if (v.readyState === WebSocket.OPEN) {
                        v.close(1001, 'agent disconnected');
                    }
                }
                audioViewers.delete(hostId);
            }
        });

        console.log(`[audio] agent connected host_id=${hostId}`);

    } else {
        // 浏览器观看者
        if (!audioViewers.has(hostId)) audioViewers.set(hostId, new Set());
        audioViewers.get(hostId).add(ws);

        // 如果是第一个观看者，通知 agent 开始推流
        if (audioViewers.get(hostId).size === 1) {
            const conn = agentConnections.get(hostId);
            if (conn?.cmdWs?.readyState === WebSocket.OPEN) {
                const devParam = deviceIdx > 0 ? deviceIdx : null;
                conn.cmdWs.send(JSON.stringify({ type: 'audio_start', device_idx: devParam }));
                console.log(`[audio] sent audio_start to agent host_id=${hostId} device_idx=${devParam}`);
            } else {
                console.warn(`[audio] no cmd agent for host_id=${hostId}`);
            }
        }

        ws.on('close', () => {
            const viewers = audioViewers.get(hostId);
            if (viewers) {
                viewers.delete(ws);
                if (viewers.size === 0) {
                    audioViewers.delete(hostId);
                    const conn = agentConnections.get(hostId);
                    if (conn?.cmdWs?.readyState === WebSocket.OPEN) {
                        conn.cmdWs.send(JSON.stringify({ type: 'audio_stop' }));
                    }
                    if (conn?.audioWs?.readyState === WebSocket.OPEN) {
                        conn.audioWs.close();
                    }
                }
            }
        });

        console.log(`[audio] browser viewer connected host_id=${hostId} device_idx=${deviceIdx}`);
    }
}

// ── /hidden 处理（隐藏桌面静默应用流）─────────────────

function handleHidden(ws, hostId, role) {
    if (role === 'agent') {
        if (!agentConnections.has(hostId)) agentConnections.set(hostId, {});
        agentConnections.get(hostId).hiddenWs = ws;

        // 通知所有等待中的浏览器：agent 已就绪，可以发送 launch 指令
        const readyViewers = hiddenViewers.get(hostId);
        if (readyViewers) {
            const readyMsg = JSON.stringify({ type: 'agent_ready' });
            for (const v of readyViewers) {
                if (v.readyState === WebSocket.OPEN) v.send(readyMsg);
            }
        }

        ws.on('message', (data) => {
            const viewers = hiddenViewers.get(hostId);
            if (!viewers) return;
            // JPEG 帧 → binary；JSON 文本响应（launch_result 等）→ text
            const isBinary = Buffer.isBuffer(data) && data.length > 0 && data[0] !== 0x7B;
            for (const v of viewers) {
                if (v.readyState === WebSocket.OPEN) v.send(data, { binary: isBinary });
            }
        });

        ws.on('close', () => {
            const conn = agentConnections.get(hostId);
            if (conn) conn.hiddenWs = null;
            const viewers = hiddenViewers.get(hostId);
            if (viewers) {
                for (const v of viewers) {
                    if (v.readyState === WebSocket.OPEN) v.close(1001, 'agent disconnected');
                }
                hiddenViewers.delete(hostId);
            }
        });

        console.log(`[hidden] agent connected host_id=${hostId}`);

    } else {
        if (!hiddenViewers.has(hostId)) hiddenViewers.set(hostId, new Set());
        hiddenViewers.get(hostId).add(ws);

        // 通知 agent 连接隐藏桌面通道
        if (hiddenViewers.get(hostId).size === 1) {
            const conn = agentConnections.get(hostId);
            if (conn?.cmdWs?.readyState === WebSocket.OPEN) {
                conn.cmdWs.send(JSON.stringify({ type: 'hidden_app_start' }));
            }
        }

        // 浏览器发来的鼠标/键盘控制 → 转发给 agent hiddenWs
        ws.on('message', (data) => {
            const agent = agentConnections.get(hostId);
            if (agent?.hiddenWs?.readyState === WebSocket.OPEN) {
                const text = Buffer.isBuffer(data) ? data.toString('utf8') : String(data);
                agent.hiddenWs.send(text);
            }
        });

        ws.on('close', () => {
            const viewers = hiddenViewers.get(hostId);
            if (viewers) {
                viewers.delete(ws);
                if (viewers.size === 0) {
                    hiddenViewers.delete(hostId);
                    const conn = agentConnections.get(hostId);
                    if (conn?.cmdWs?.readyState === WebSocket.OPEN) {
                        conn.cmdWs.send(JSON.stringify({ type: 'hidden_app_stop' }));
                    }
                    if (conn?.hiddenWs?.readyState === WebSocket.OPEN) {
                        conn.hiddenWs.close();
                    }
                }
            }
        });

        console.log(`[hidden] browser viewer connected host_id=${hostId}`);
    }
}

// ── 工具函数 ───────────────────────────────────────────

function notifyViewers(hostId, message) {
    const viewers = screenViewers.get(hostId);
    if (!viewers) return;
    for (const v of viewers) {
        if (v.readyState === WebSocket.OPEN) v.send(message);
    }
}

// ── 启动 ───────────────────────────────────────────────

httpServer.listen(PORT, () => {
    console.log(`WatchDog WS relay listening on ws://0.0.0.0:${PORT}`);
    console.log(`Health check: http://localhost:${PORT}/health`);
});

process.on('SIGTERM', () => {
    console.log('SIGTERM received, shutting down...');
    httpServer.close(() => process.exit(0));
});

