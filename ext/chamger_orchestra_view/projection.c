/* Chamber Orchestra ViewBundle, MIT license. */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "view_internal.h"
#include "Zend/zend_smart_str.h"
#include "ext/json/php_json.h"

/* A nested descriptor is [field name, exact class name, child fields].
 * Resolve each offset once per batch. No class autoload or PHP callback here. */
typedef struct view_field {
    zend_string *name;
    uint32_t offset;
    zend_string *encoded;
    zend_class_entry *child_ce;
    struct view_field *children;
    uint32_t child_count;
} view_field;

static void release_fields(view_field *fields, uint32_t count)
{
    for (uint32_t i = 0; i < count; ++i) {
        if (fields[i].encoded) {
            zend_string_release(fields[i].encoded);
        }
        if (fields[i].children) {
            release_fields(fields[i].children, fields[i].child_count);
            efree(fields[i].children);
        }
    }
}

static bool prepare_fields(zend_class_entry *ce, HashTable *names, view_field *fields, uint32_t *count, uint32_t depth, uint32_t *budget)
{
    if (depth > 8 || zend_hash_num_elements(names) > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS
        || zend_hash_num_elements(names) > *budget) {
        return false;
    }
    *budget -= zend_hash_num_elements(names);
    zval *entry;
    ZEND_HASH_FOREACH_VAL(names, entry) {
        zval *key = entry, *class_name = NULL, *sub = NULL;
        if (Z_TYPE_P(entry) == IS_ARRAY) {
            key = zend_hash_index_find(Z_ARRVAL_P(entry), 0);
            class_name = zend_hash_index_find(Z_ARRVAL_P(entry), 1);
            sub = zend_hash_index_find(Z_ARRVAL_P(entry), 2);
            if (!class_name || Z_TYPE_P(class_name) != IS_STRING || !sub || Z_TYPE_P(sub) != IS_ARRAY) {
                return false;
            }
        }
        if (!key || Z_TYPE_P(key) != IS_STRING) {
            return false;
        }
        zend_string *name = Z_STR_P(key);
        zend_property_info *info = plain_class_property(ce, name);
        if (!info) {
            return false;
        }
        for (uint32_t i = 0; i < *count; ++i) {
            if (fields[i].offset == info->offset) {
                return false;
            }
        }
        view_field *f = &fields[(*count)++];
        *f = (view_field){.name = name, .offset = info->offset};
        if (sub) {
            f->child_ce = zend_lookup_class_ex(Z_STR_P(class_name), NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
            uint32_t n = zend_hash_num_elements(Z_ARRVAL_P(sub));
            if (!f->child_ce || f->child_ce->type != ZEND_USER_CLASS || n > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS) {
                return false;
            }
            f->children = safe_emalloc(n ? n : 1, sizeof(view_field), 0);
            if (!prepare_fields(f->child_ce, Z_ARRVAL_P(sub), f->children, &f->child_count, depth + 1, budget)) {
                return false;
            }
        }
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
        view_field *f = &fields[i];
        if (f->children) {
            if (Z_TYPE_P(value) != IS_OBJECT || Z_OBJCE_P(value) != f->child_ce || !plain_object(Z_OBJ_P(value))) {
                return false;
            }
            if (!json) {
                zval child;
                if (!project_row(Z_OBJ_P(value), f->children, f->child_count, &child, NULL)) {
                    zval_ptr_dtor(&child);
                    return false;
                }
                zend_hash_add_new(Z_ARRVAL_P(out), f->name, &child);
                continue;
            }
        } else if (Z_TYPE_P(value) < IS_FALSE || Z_TYPE_P(value) > IS_STRING) {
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
        if (f->children) {
            if (!project_row(Z_OBJ_P(value), f->children, f->child_count, NULL, json)) {
                return false;
            }
        } else if (php_json_encode(json, value, VIEW_JSON_FLAGS) != SUCCESS) {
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
    uint32_t budget = 1024;
    if (!plain_object(Z_OBJ_P(head)) || !prepare_fields(Z_OBJCE_P(head), names, fields, &count, 0, &budget)) {
        release_fields(fields, count);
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
    release_fields(fields, count);
    if (!encode) {
        if (!ok) {
            zval_ptr_dtor(return_value);
            RETURN_NULL();
        }
        return;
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
