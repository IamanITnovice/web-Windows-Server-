'use strict';

/**
 * WatchDog WS Token 验证（与 PHP WatchDog_Auth::generate_ws_token 对应）。
 * Token 格式：base64( host_id|expires|nonce|sig )
 * sig = HMAC-SHA256(host_id|expires|nonce, WS_SECRET)
 */

const crypto = require('crypto');

const WS_SECRET = process.env.WS_SECRET || '';

/**
 * 验证 token，返回 host_id (int) 或 null。
 */
function verifyToken(token) {
    if (!token) return null;

    let decoded;
    try {
        decoded = Buffer.from(token, 'base64').toString('utf8');
    } catch {
        return null;
    }

    const parts = decoded.split('|');
    if (parts.length !== 4) return null;

    const [hostIdStr, expiresStr, nonce, sig] = parts;
    const expires = parseInt(expiresStr, 10);

    if (Date.now() / 1000 > expires) return null;

    const payload  = `${hostIdStr}|${expiresStr}|${nonce}`;
    const expected = crypto
        .createHmac('sha256', WS_SECRET)
        .update(payload)
        .digest('hex');

    if (!crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(sig))) return null;

    return parseInt(hostIdStr, 10);
}

module.exports = { verifyToken };
