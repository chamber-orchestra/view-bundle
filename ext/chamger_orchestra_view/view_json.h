/* Chamber Orchestra ViewBundle, MIT license. */
#ifndef CHAMGER_VIEW_JSON_H
#define CHAMGER_VIEW_JSON_H

#include "view_internal.h"
#include "Zend/zend_smart_str.h"
#include "ext/json/php_json.h"

/* PHP 8.6 tracks more than the error code. Preserve the entire native state
 * whenever an encoder declines or promises to leave json_last_error() alone. */
#if PHP_VERSION_ID >= 80600
typedef php_json_error_details view_json_state;
# define VIEW_JSON_STATE JSON_G(error_details)
# define VIEW_JSON_ERROR (VIEW_JSON_STATE.code)
static inline void view_clear_json_error(void)
{
    php_json_error_details_clear(&VIEW_JSON_STATE);
}
#else
typedef php_json_error_code view_json_state;
# define VIEW_JSON_STATE JSON_G(error_code)
# define VIEW_JSON_ERROR VIEW_JSON_STATE
static inline void view_clear_json_error(void)
{
    VIEW_JSON_STATE = PHP_JSON_ERROR_NONE;
}
#endif

#if defined(__aarch64__) && defined(__ARM_NEON) && !defined(VIEW_NO_NEON)
# include <arm_neon.h>
# define VIEW_ASCII_LIMIT 256

/* Map the low nibble to the escape candidate. '<' and '\\' share 0xc,
 * so test the backslash separately. Unsigned subtraction rejects both
 * control bytes below space and bytes outside the printable ASCII range. */
static zend_always_inline uint8x16_t view_ascii_score(const unsigned char *p)
{
    static const uint8_t specials[16] = {
        [2] = '"', [6] = '&', [7] = '\'', [12] = '<', [14] = '>', [15] = '/'
    };
    uint8x16_t v = vld1q_u8(p);
    uint8x16_t index = vandq_u8(v, vdupq_n_u8(15));
    uint8x16_t escape = vceqq_u8(v, vqtbl1q_u8(vld1q_u8(specials), index));
    uint8x16_t bad = vorrq_u8(escape, vceqq_u8(v, vdupq_n_u8('\\')));
    uint8x16_t shifted = vsubq_u8(v, vdupq_n_u8(0x20));
    return vorrq_u8(bad, shifted);
}

static zend_always_inline bool view_plain_block(const unsigned char *p)
{
    return vmaxvq_u8(view_ascii_score(p)) <= 0x7e - 0x20;
}
#else
# define VIEW_ASCII_LIMIT 64
#endif

/* One buffer extension for the delimiter, escaped name and colon. */
static zend_always_inline void view_append_key(smart_str *buf, zend_string *key, bool first)
{
    size_t len = ZSTR_LEN(key);
    char *out = smart_str_extend(buf, len + 2);
    out[0] = first ? '{' : ',';
    /* Copy the two ends for common short keys. Overlap is intentional and
     * both loads stay within the encoded string, including on strict targets. */
    if (len >= 8 && len <= 16) {
        memcpy(out + 1, ZSTR_VAL(key), 8);
        memcpy(out + 1 + len - 8, ZSTR_VAL(key) + len - 8, 8);
    } else if (len >= 4 && len < 8) {
        memcpy(out + 1, ZSTR_VAL(key), 4);
        memcpy(out + 1 + len - 4, ZSTR_VAL(key) + len - 4, 4);
    } else {
        memcpy(out + 1, ZSTR_VAL(key), len);
    }
    out[len + 1] = ':';
}

/* This fast path is specific to JsonResponse's four JSON_HEX flags.
 * Any non-ASCII byte, control or escaped character stays with ext/json. */
static zend_always_inline bool view_plain_ascii(const unsigned char *bytes, size_t len)
{
    static const unsigned char escape[128] = {
        ['"'] = 1, ['\\'] = 1, ['/'] = 1, ['<'] = 1, ['>'] = 1, ['&'] = 1, ['\''] = 1
    };
#if defined(__aarch64__) && defined(__ARM_NEON) && !defined(VIEW_NO_NEON)
    if (len >= 16) {
        for (size_t i = 0; i < len - 16; i += 16) {
            if (!view_plain_block(bytes + i)) {
                return false;
            }
        }
        /* An overlapping tail avoids any read beyond the string. */
        return view_plain_block(bytes + len - 16);
    }
#endif
    for (size_t i = 0; i < len; ++i) {
        unsigned char c = bytes[i];
        if (c < 0x20 || c >= 0x7f || escape[c]) {
            return false;
        }
    }
    return true;
}

#define VIEW_UTF8_LIMIT 4096
#define VIEW_SPARSE_LIMIT 32

/* Byte-for-byte replacements for VIEW_JSON_FLAGS. */
static const char view_escapes[128][7] = {
    "\\u0000", "\\u0001", "\\u0002", "\\u0003", "\\u0004", "\\u0005", "\\u0006", "\\u0007",
    "\\b", "\\t", "\\n", "\\u000b", "\\f", "\\r", "\\u000e", "\\u000f",
    "\\u0010", "\\u0011", "\\u0012", "\\u0013", "\\u0014", "\\u0015", "\\u0016", "\\u0017",
    "\\u0018", "\\u0019", "\\u001a", "\\u001b", "\\u001c", "\\u001d", "\\u001e", "\\u001f",
    ['"'] = "\\u0022", ['\\'] = "\\\\", ['/'] = "\\/", ['<'] = "\\u003C",
    ['>'] = "\\u003E", ['&'] = "\\u0026", ['\''] = "\\u0027"
};

#if defined(__aarch64__) && defined(__AARCH64EL__) && defined(__ARM_NEON) && !defined(VIEW_NO_NEON)
/* JSON_HEX strings with at most 32 escapes. Non-ASCII strings stay
 * on the UTF-8 path. The caller bounds len to 4096. Never change the buffer
 * until the entire input has been checked. */
static inline bool view_write_sparse(smart_str *buf, const unsigned char *s, size_t len)
{
    ZEND_ASSERT(len <= VIEW_UTF8_LIMIT);
    size_t count = 0, extra = 0, i = 0;
    uint16_t positions[VIEW_SPARSE_LIMIT];
    for (; len - i >= 16; i += 16) {
        /* Each nibble is 0xf for one byte that requires special handling.
         * The low nibble represents the first byte on little-endian ARM. */
        uint8x16_t bad = vcgtq_u8(view_ascii_score(s + i), vdupq_n_u8(94));
        uint8x8_t flags = vshrn_n_u16(vreinterpretq_u16_u8(bad), 4);
        uint64_t mask = vget_lane_u64(vreinterpret_u64_u8(flags), 0);
        while (mask) {
            unsigned bit = (unsigned)__builtin_ctzll(mask);
            size_t offset = i + bit / 4;
            unsigned char c = s[offset];
            if (c >= 0x7f || count == VIEW_SPARSE_LIMIT) {
                return false;
            }
            positions[count++] = (uint16_t)offset;
            extra += view_escapes[c][2] ? 5 : 1;
            mask &= ~(UINT64_C(15) << bit);
        }
    }
    for (; i < len; ++i) {
        unsigned char c = s[i];
        if (c >= 0x7f) {
            return false;
        }
        if (view_escapes[c][0]) {
            if (count == VIEW_SPARSE_LIMIT) {
                return false;
            }
            positions[count++] = (uint16_t)i;
            extra += view_escapes[c][2] ? 5 : 1;
        }
    }
    char *out = smart_str_extend(buf, len + extra + 2);
    *out++ = '"';
    size_t cursor = 0;
    for (size_t j = 0; j < count; ++j) {
        size_t plain = positions[j] - cursor;
        memcpy(out, s + cursor, plain);
        out += plain;
        const char *replacement = view_escapes[s[positions[j]]];
        size_t width = replacement[2] ? 6 : 2;
        memcpy(out, replacement, width);
        out += width;
        cursor = positions[j] + 1;
    }
    memcpy(out, s + cursor, len - cursor);
    out[len - cursor] = '"';
    return true;
}
#endif

/* Encode only complete, canonical UTF-8 under VIEW_JSON_FLAGS. Delay the
 * append until validation succeeds so ext/json can handle any failure. */
static zend_never_inline bool view_write_utf8(smart_str *buf, const unsigned char *s, size_t len)
{
    static const char hex[] =
        "000102030405060708090a0b0c0d0e0f"
        "101112131415161718191a1b1c1d1e1f"
        "202122232425262728292a2b2c2d2e2f"
        "303132333435363738393a3b3c3d3e3f"
        "404142434445464748494a4b4c4d4e4f"
        "505152535455565758595a5b5c5d5e5f"
        "606162636465666768696a6b6c6d6e6f"
        "707172737475767778797a7b7c7d7e7f"
        "808182838485868788898a8b8c8d8e8f"
        "909192939495969798999a9b9c9d9e9f"
        "a0a1a2a3a4a5a6a7a8a9aaabacadaeaf"
        "b0b1b2b3b4b5b6b7b8b9babbbcbdbebf"
        "c0c1c2c3c4c5c6c7c8c9cacbcccdcecf"
        "d0d1d2d3d4d5d6d7d8d9dadbdcdddedf"
        "e0e1e2e3e4e5e6e7e8e9eaebecedeeef"
        "f0f1f2f3f4f5f6f7f8f9fafbfcfdfeff";
    /* At most six bytes per input byte, including JSON_HEX escapes.
     * This reserves at most 24578 bytes beyond the committed length. */
    ZEND_ASSERT(len <= VIEW_UTF8_LIMIT);
    smart_str_alloc(buf, 6 * len + 2, false);
    char *out = ZSTR_VAL(buf->s) + ZSTR_LEN(buf->s);
    *out++ = '"';
    for (size_t i = 0; i < len; ++i) {
        unsigned char lead = s[i];
        if (lead < 0x80) {
            const char *replacement = view_escapes[lead];
            if (!replacement[0]) {
                *out++ = (char)lead;
            } else if (replacement[2]) {
                memcpy(out, replacement, 6);
                out += 6;
            } else {
                memcpy(out, replacement, 2);
                out += 2;
            }
            continue;
        }
        if (lead < 0xc2 || lead > 0xf4 || i + 1 == len || (s[i + 1] & 0xc0) != 0x80) {
            return false;
        }
        unsigned code;
        if (EXPECTED(lead < 0xe0)) {
            code = ((lead & 31u) << 6) | (s[++i] & 63u);
        } else {
            if (i + 2 >= len || (s[i + 2] & 0xc0) != 0x80) {
                return false;
            }
            if (lead >= 0xf0) {
                if (i + 3 >= len || (s[i + 3] & 0xc0) != 0x80) {
                    return false;
                }
                code = ((lead & 7u) << 18) | ((s[i + 1] & 63u) << 12)
                    | ((s[i + 2] & 63u) << 6) | (s[i + 3] & 63u);
                if (code < 0x10000 || code > 0x10ffff) {
                    return false;
                }
                code -= 0x10000;
                unsigned high = 0xd800 + (code >> 10);
                out[0] = '\\';
                out[1] = 'u';
                memcpy(out + 2, hex + 2 * (high >> 8), 2);
                memcpy(out + 4, hex + 2 * (high & 255), 2);
                out += 6;
                code = 0xdc00 + (code & 1023);
                i += 3;
            } else {
                code = ((lead & 15u) << 12) | ((s[i + 1] & 63u) << 6) | (s[i + 2] & 63u);
                if (code < 0x800 || (code >= 0xd800 && code <= 0xdfff)) {
                    return false;
                }
                i += 2;
            }
        }
        out[0] = '\\';
        out[1] = 'u';
        memcpy(out + 2, hex + 2 * (code >> 8), 2);
        memcpy(out + 4, hex + 2 * (code & 255), 2);
        out += 6;
    }
    *out++ = '"';
    ZSTR_LEN(buf->s) = (size_t)(out - ZSTR_VAL(buf->s));
    return true;
}

static zend_always_inline bool view_append_scalar(smart_str *buf, zval *v)
{
    switch (Z_TYPE_P(v)) {
        case IS_LONG:
            smart_str_append_long(buf, Z_LVAL_P(v));
            return true;
        case IS_TRUE:
            smart_str_appends(buf, "true");
            return true;
        case IS_FALSE:
            smart_str_appends(buf, "false");
            return true;
        case IS_STRING: {
            size_t n = Z_STRLEN_P(v);
            const unsigned char *bytes = (const unsigned char *) Z_STRVAL_P(v);
            if (n >= 2 && n <= VIEW_UTF8_LIMIT && bytes[0] >= 0xc2 && bytes[0] <= 0xf4) {
                if (view_write_utf8(buf, bytes, n)) {
                    return true;
                }
                break;
            }
            if (n <= VIEW_ASCII_LIMIT && view_plain_ascii(bytes, n)) {
                char *out = smart_str_extend(buf, n + 2);
                out[0] = '"';
                memcpy(out + 1, Z_STRVAL_P(v), n);
                out[n + 1] = '"';
                return true;
            }
#if defined(__aarch64__) && defined(__AARCH64EL__) && defined(__ARM_NEON) && !defined(VIEW_NO_NEON)
            if (n >= 64 && n <= VIEW_UTF8_LIMIT && view_write_sparse(buf, bytes, n)) {
                return true;
            }
#endif
            if (n >= 4 && n <= VIEW_UTF8_LIMIT && bytes[0] < 0x80 && view_write_utf8(buf, bytes, n)) {
                return true;
            }
            break;
        }
    }
    return php_json_encode(buf, v, VIEW_JSON_FLAGS) == SUCCESS;
}
#endif
