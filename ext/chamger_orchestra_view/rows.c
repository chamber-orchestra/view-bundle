/* Chamber Orchestra ViewBundle, MIT license. */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "view_json.h"

typedef struct {
    zend_string *name;
    zend_string *key;
    uint32_t mask;
} row_field;

static uint32_t row_mask(zend_string *type)
{
    size_t len = ZSTR_LEN(type);
    const char *s = ZSTR_VAL(type);
    uint32_t mask = 0;
    if (len && *s == '?') {
        mask = MAY_BE_NULL;
        ++s;
        --len;
    }
    if (len == 3 && !memcmp(s, "int", 3)) {
        return mask | MAY_BE_LONG;
    }
    if (len == 6 && !memcmp(s, "string", 6)) {
        return mask | MAY_BE_STRING;
    }
    if (len == 4 && !memcmp(s, "bool", 4)) {
        return mask | MAY_BE_BOOL;
    }
    if (len == 5 && !memcmp(s, "float", 5)) {
        return mask | MAY_BE_DOUBLE;
    }
    return 0;
}

/* Never call user code while borrowing keys or row slots. Numeric positions
 * are enabled by the bundle only after checking ordered result metadata. */
PHP_FUNCTION(chamger_orchestra_view_try_rows)
{
    HashTable *rows, *schema;
    bool numeric, open, close;
    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_ARRAY_HT(rows)
        Z_PARAM_ARRAY_HT(schema)
        Z_PARAM_BOOL(numeric)
        Z_PARAM_BOOL(open)
        Z_PARAM_BOOL(close)
    ZEND_PARSE_PARAMETERS_END();

    if (!zend_hash_num_elements(rows) || !zend_hash_num_elements(schema)
        || zend_hash_num_elements(schema) > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS) {
        RETURN_NULL();
    }

    php_json_error_details saved = JSON_G(error_details);
    php_json_error_details_clear(&JSON_G(error_details));
    smart_str buf = {0};
    row_field fields[CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS];
    uint32_t count = 0;
    bool success = false;
    zend_string *name;
    zval *type;
    ZEND_HASH_FOREACH_STR_KEY_VAL(schema, name, type) {
        if (!name || !ZSTR_LEN(name) || Z_TYPE_P(type) != IS_STRING) {
            goto done;
        }
        uint32_t mask = row_mask(Z_STR_P(type));
        if (!mask) {
            goto done;
        }
        zend_string *key = php_json_encode_string(ZSTR_VAL(name), ZSTR_LEN(name), VIEW_JSON_FLAGS);
        if (!key) {
            goto done;
        }
        fields[count++] = (row_field){name, key, mask};
    } ZEND_HASH_FOREACH_END();

    if (open) {
        smart_str_appends(&buf, "{\"data\":[");
    }
    zval *row;
    ZEND_HASH_FOREACH_VAL(rows, row) {
        if (Z_TYPE_P(row) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(row)) != count) {
            goto done;
        }
        HashTable *values = Z_ARRVAL_P(row);
        if (numeric && (!HT_IS_PACKED(values) || !HT_IS_WITHOUT_HOLES(values))) {
            goto done;
        }
        if (!open) {
            smart_str_appendc(&buf, ',');
        }
        open = false;
        bool empty = true;
        for (uint32_t i = 0; i < count; ++i) {
            const row_field *field = &fields[i];
            zval *value = numeric ? &values->arPacked[i] : zend_hash_find(values, field->name);
            if (!value || Z_TYPE_P(value) > IS_STRING || !(field->mask & (1u << Z_TYPE_P(value)))) {
                goto done;
            }
            if (Z_TYPE_P(value) == IS_NULL) {
                continue;
            }
            view_append_key(&buf, field->key, empty);
            empty = false;
            if (!view_append_scalar(&buf, value)) {
                goto done;
            }
        }
        if (empty) {
            smart_str_appends(&buf, "[]");
        } else {
            smart_str_appendc(&buf, '}');
        }
    } ZEND_HASH_FOREACH_END();
    if (close) {
        smart_str_appends(&buf, "]}");
    }
    success = JSON_G(error_details).code == PHP_JSON_ERROR_NONE;

done:
    JSON_G(error_details) = saved;
    for (uint32_t i = 0; i < count; ++i) {
        zend_string_release(fields[i].key);
    }
    if (!success) {
        smart_str_free(&buf);
        RETURN_NULL();
    }
    smart_str_0(&buf);
    RETURN_STR(buf.s);
}