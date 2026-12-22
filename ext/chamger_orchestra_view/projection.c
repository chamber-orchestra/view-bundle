/* Chamber Orchestra ViewBundle, MIT license. */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "view_internal.h"
#include "Zend/zend_smart_str.h"
#include "ext/json/php_json.h"

/* The HTTP fast path uses exactly JsonResponse::DEFAULT_ENCODING_OPTIONS. */
#define VIEW_JSON_FLAGS (PHP_JSON_HEX_TAG | PHP_JSON_HEX_AMP | PHP_JSON_HEX_APOS | PHP_JSON_HEX_QUOT)

typedef struct {
    zend_string *name;
    uint32_t offset;
    zend_string *encoded;
} view_field;

static bool prepare_fields(zend_object *sample, HashTable *names, view_field *fields, uint32_t *count)
{
    if (!plain_object(sample) || zend_hash_num_elements(names) > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS) {
        return false;
    }

    zval *entry;
    ZEND_HASH_FOREACH_VAL(names, entry) {
        if (Z_TYPE_P(entry) != IS_STRING) {
            return false;
        }
        zend_string *name = Z_STR_P(entry);
        zend_property_info *info = plain_property(sample, name);
        if (!info) {
            return false;
        }
        for (uint32_t i = 0; i < *count; ++i) {
            if (fields[i].offset == info->offset) {
                return false;
            }
        }
        fields[(*count)++] = (view_field){name, info->offset, NULL};
    } ZEND_HASH_FOREACH_END();
    return true;
}

/* Skip nulls in metadata order, including the bundle's [] for an empty row.
 * PHP's JSON extension handles UTF-8, escaping, float precision and integers. */
static bool project_row(zend_object *row, view_field *fields, uint32_t count, zval *out, smart_str *json)
{
    bool empty = true;
    if (!json) {
        array_init_size(out, count);
    }
    for (uint32_t i = 0; i < count; ++i) {
        zval *value = OBJ_PROP(row, fields[i].offset);
        if (Z_TYPE_P(value) == IS_NULL) {
            continue;
        }
        if (Z_TYPE_P(value) < IS_FALSE || Z_TYPE_P(value) > IS_STRING) {
            return false;
        }
        if (!json) {
            Z_TRY_ADDREF_P(value);
            zend_hash_add_new(Z_ARRVAL_P(out), fields[i].name, value);
            continue;
        }
        if (!fields[i].encoded) {
            zend_string *name = fields[i].name;
            fields[i].encoded = php_json_encode_string(ZSTR_VAL(name), ZSTR_LEN(name), VIEW_JSON_FLAGS);
            if (!fields[i].encoded) {
                return false;
            }
        }
        smart_str_appendc(json, empty ? '{' : ',');
        empty = false;
        smart_str_append(json, fields[i].encoded);
        smart_str_appendc(json, ':');
        if (php_json_encode(json, value, VIEW_JSON_FLAGS) != SUCCESS) {
            return false;
        }
    }
    if (json) {
        if (empty) {
            smart_str_appends(json, "[]");
        } else {
            smart_str_appendc(json, '}');
        }
    }
    return true;
}

static void project(INTERNAL_FUNCTION_PARAMETERS, bool encode)
{
    zval *data;
    HashTable *names;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_ZVAL(data)
        Z_PARAM_ARRAY_HT(names)
    ZEND_PARSE_PARAMETERS_END();

    bool list = Z_TYPE_P(data) == IS_ARRAY;
    if (!list && Z_TYPE_P(data) != IS_OBJECT) {
        RETURN_NULL();
    }
    if (list && !zend_array_is_list(Z_ARRVAL_P(data))) {
        RETURN_NULL();
    }
    zval *head = list ? zend_hash_index_find(Z_ARRVAL_P(data), 0) : data;
    if (!head || Z_TYPE_P(head) != IS_OBJECT) {
        RETURN_NULL();
    }
    view_field fields[CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS];
    uint32_t count = 0;
    if (!prepare_fields(Z_OBJ_P(head), names, fields, &count)) {
        RETURN_NULL();
    }

    smart_str buffer = {0};
    smart_str *json = encode ? &buffer : NULL;
    php_json_error_details saved = JSON_G(error_details);
    bool ok = true;
    if (encode) {
        php_json_error_details_clear(&JSON_G(error_details));
        smart_str_appends(json, "{\"data\":");
    }
    if (list) {
        if (encode) {
            smart_str_appendc(json, '[');
        } else {
            array_init_size(return_value, zend_hash_num_elements(Z_ARRVAL_P(data)));
        }
        bool first = true;
        zval *row;
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(data), row) {
            if (Z_TYPE_P(row) != IS_OBJECT || Z_OBJCE_P(row) != Z_OBJCE_P(head) || !plain_object(Z_OBJ_P(row))) {
                ok = false;
                break;
            }
            if (encode && !first) {
                smart_str_appendc(json, ',');
            }
            first = false;
            zval result;
            ok = project_row(Z_OBJ_P(row), fields, count, &result, json);
            if (!encode) {
                add_next_index_zval(return_value, &result);
            }
            if (!ok) {
                break;
            }
        } ZEND_HASH_FOREACH_END();
        if (encode) {
            smart_str_appendc(json, ']');
        }
    } else {
        ok = project_row(Z_OBJ_P(head), fields, count, return_value, json);
    }
    if (!encode) {
        if (!ok) {
            zval_ptr_dtor(return_value);
            RETURN_NULL();
        }
        return;
    }
    for (uint32_t i = 0; i < count; ++i) {
        if (fields[i].encoded) {
            zend_string_release(fields[i].encoded);
        }
    }
    if (!ok || JSON_G(error_details).code != PHP_JSON_ERROR_NONE) {
        JSON_G(error_details) = saved;
        smart_str_free(json);
        RETURN_NULL();
    }
    smart_str_appendc(json, '}');
    smart_str_0(json);
    RETURN_STR(buffer.s);
}

PHP_FUNCTION(chamger_orchestra_view_try_normalize)
{
    project(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

PHP_FUNCTION(chamger_orchestra_view_try_json)
{
    project(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}
