/* Chamber Orchestra ViewBundle, MIT license. */
#ifndef CHAMGER_VIEW_JSON_H
#define CHAMGER_VIEW_JSON_H

#include "view_internal.h"
#include "Zend/zend_smart_str.h"
#include "ext/json/php_json.h"

#if defined(__aarch64__) && defined(__ARM_NEON) && !defined(VIEW_NO_NEON)
# include <arm_neon.h>
# define VIEW_ASCII_LIMIT 256

/* Map the low nibble to the escape candidate. '<' and '\\' share 0xc,
 * so test the backslash separately. Unsigned subtraction rejects both
 * control bytes below space and bytes outside the printable ASCII range. */
static zend_always_inline bool view_plain_block(const unsigned char *p)
{
    static const uint8_t specials[16] = {
        [2] = '"', [6] = '&', [7] = '\'', [12] = '<', [14] = '>', [15] = '/'
    };
    uint8x16_t v = vld1q_u8(p);
    uint8x16_t index = vandq_u8(v, vdupq_n_u8(15));
    uint8x16_t escape = vceqq_u8(v, vqtbl1q_u8(vld1q_u8(specials), index));
    uint8x16_t bad = vorrq_u8(escape, vceqq_u8(v, vdupq_n_u8('\\')));
    uint8x16_t shifted = vsubq_u8(v, vdupq_n_u8(0x20));
    return vmaxvq_u8(vorrq_u8(bad, shifted)) <= 0x7e - 0x20;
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
    memcpy(out + 1, ZSTR_VAL(key), len);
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
            if (n <= VIEW_ASCII_LIMIT && view_plain_ascii((const unsigned char *) Z_STRVAL_P(v), n)) {
                char *out = smart_str_extend(buf, n + 2);
                out[0] = '"';
                memcpy(out + 1, Z_STRVAL_P(v), n);
                out[n + 1] = '"';
                return true;
            }
            break;
        }
    }
    return php_json_encode(buf, v, VIEW_JSON_FLAGS) == SUCCESS;
}
#endif
