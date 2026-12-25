// Prüft den Link auf ein Segment (Hörfunk über HLS oder Video) nach denselben Regeln wie der Verteiler am Origin (services/balancer/src/hls.rs):
// HMAC-SHA256 als Hex über "<pfad>\n<session>\n<expires>" mit dem Schlüssel aus HLS_SIGNING_KEY. Zuerst zählt die
// Signatur, dann die Frist; der Link gilt bis einschließlich der Sekunde in expires.
// Ergebnis für nginx: ok, expired, invalid oder off (ohne Schlüssel ist HLS auf diesem Server aus).
import crypto from 'crypto';

// Pfad eines Segments, wie der Encoder es schreibt: /hls/<kürzel>/<qualität>/<nummer>.aac; mit Bild, wie die Annahme
// von Video es schreibt: /video/<kürzel>/<qualität>/<nummer>.ts. Endung und Anfang gehören zusammen.
var SEGMENT = /^\/(hls\/[A-Za-z0-9_-]+\/[A-Za-z0-9_-]+\/[0-9]{1,19}\.aac|video\/[A-Za-z0-9_-]+\/[A-Za-z0-9_-]+\/[0-9]{1,19}\.ts)$/;
// Sitzungsschlüssel: 128 Bit als Base64url. Frist: Ziffern ohne führende Null, höchstens 15 Stellen.
var SESSION = /^[A-Za-z0-9_-]{22}$/;
var EXPIRES = /^(0|[1-9][0-9]{0,14})$/;
var SIGNATURE = /^[0-9a-f]{64}$/;

// Wert eines Parameters aus der rohen Abfrage, so wie er dasteht; der erste Treffer zählt.
function value(query, name) {
    var pairs = query.split('&');
    for (var i = 0; i < pairs.length; i++) {
        var at = pairs[i].indexOf('=');
        if (at > 0 && pairs[i].substring(0, at) === name) {
            return pairs[i].substring(at + 1);
        }
    }
    return null;
}

// Vergleich ohne frühes Ende: Die Dauer verrät nicht, wie viele Zeichen stimmen.
function same(a, b) {
    if (a.length !== b.length) {
        return false;
    }
    var difference = 0;
    for (var i = 0; i < a.length; i++) {
        difference |= a.charCodeAt(i) ^ b.charCodeAt(i);
    }
    return difference === 0;
}

function verdict(key, target, now) {
    if (!key) {
        return 'off';
    }
    var split = target.indexOf('?');
    var path = split < 0 ? target : target.substring(0, split);
    var query = split < 0 ? '' : target.substring(split + 1);
    var session = value(query, 'session');
    var expires = value(query, 'expires');
    var signature = value(query, 'signature');
    if (!SEGMENT.test(path) || session === null || expires === null || signature === null
        || !SESSION.test(session) || !EXPIRES.test(expires) || !SIGNATURE.test(signature)) {
        return 'invalid';
    }
    var expected = crypto.createHmac('sha256', key).update(path + '\n' + session + '\n' + expires).digest('hex');
    if (!same(expected, signature)) {
        return 'invalid';
    }
    return now > Number(expires) ? 'expired' : 'ok';
}

function check(r) {
    return verdict(process.env.HLS_SIGNING_KEY, r.variables.request_uri, Math.floor(Date.now() / 1000));
}

export default { check, verdict };
