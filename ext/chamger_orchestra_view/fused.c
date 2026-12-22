/* Chamber Orchestra ViewBundle, MIT license. */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "view_internal.h"
#include "Zend/zend_smart_str.h"
#include "ext/json/php_json.h"

typedef struct {
    uint32_t offset;
    zend_property_info *target;
    zval *fixed;
    zend_string *key;
} mapped_field;

/* The bundle supplies the exact ordered intersection of the metadata and
 * the binding plan. Reject any shape requiring userland code or coercion. */
PHP_FUNCTION(chamger_orchestra_view_try_map_json)
{
    HashTable *rows, *names;
    zend_string *class_name;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_ARRAY_HT(rows)
        Z_PARAM_STR(class_name)
        Z_PARAM_ARRAY_HT(names)
    ZEND_PARSE_PARAMETERS_END();

    if (!zend_hash_num_elements(rows) || !zend_hash_num_elements(names)
        || zend_hash_num_elements(names) > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS) {
        RETURN_NULL();
    }
    zend_class_entry *ce = zend_lookup_class_ex(class_name, NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    if (!ce || ce->type != ZEND_USER_CLASS || ce->__get || ce->__set || ce->destructor || ce->create_object
        || !(ce->ce_flags & ZEND_ACC_CONSTANTS_UPDATED)
        || (ce->ce_flags & (ZEND_ACC_EXPLICIT_ABSTRACT_CLASS | ZEND_ACC_INTERFACE | ZEND_ACC_TRAIT | ZEND_ACC_ENUM))
        || !ce->constructor || !ce->constructor->common.scope
        || !zend_string_equals_literal(ce->constructor->common.scope->name, "ChamberOrchestra\\ViewBundle\\View\\BindView")) {
        RETURN_NULL();
    }
    zval *head = NULL;
    ZEND_HASH_FOREACH_VAL(rows, head) {
        break;
    } ZEND_HASH_FOREACH_END();
    if (!head || Z_TYPE_P(head) != IS_OBJECT || !plain_object(Z_OBJ_P(head))) {
        RETURN_NULL();
    }

    mapped_field fields[CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS];
    uint32_t count = 0;
    php_json_error_details saved = JSON_G(error_details);
    php_json_error_details_clear(&JSON_G(error_details));
    smart_str buf = {0};
    zval *field;
    ZEND_HASH_FOREACH_VAL(names, field) {
        if (Z_TYPE_P(field) != IS_STRING) {
            goto decline;
        }
        zend_string *name = Z_STR_P(field);
        zend_property_info *src = plain_property(Z_OBJ_P(head), name);
        zend_property_info *dst = plain_class_property(ce, name);
        if (!src || !dst || (dst->flags & (ZEND_ACC_READONLY | ZEND_ACC_PRIVATE_SET | ZEND_ACC_PROTECTED_SET))) {
            goto decline;
        }
        for (uint32_t i = 0; i < count; ++i) {
            if (fields[i].target == dst) {
                goto decline;
            }
        }
        zval *initial = &ce->default_properties_table[OBJ_PROP_TO_NUM(dst->offset)];
        zend_string *key = php_json_encode_string(ZSTR_VAL(name), ZSTR_LEN(name), VIEW_JSON_FLAGS);
        if (!key) {
            goto decline;
        }
        fields[count++] = (mapped_field){src->offset, dst,
            Z_TYPE_P(initial) <= IS_NULL ? NULL : initial, key};
    } ZEND_HASH_FOREACH_END();

    smart_str_appends(&buf, "{\"data\":[");
    bool first = true;
    zval *row;
    ZEND_HASH_FOREACH_VAL(rows, row) {
        if (Z_TYPE_P(row) != IS_OBJECT || Z_OBJCE_P(row) != Z_OBJCE_P(head) || !plain_object(Z_OBJ_P(row))) {
            goto decline;
        }
        if (!first) {
            smart_str_appendc(&buf, ',');
        }
        first = false;
        bool empty = true;
        for (uint32_t i = 0; i < count; ++i) {
            mapped_field *f = &fields[i];
            zval *v = f->fixed ? f->fixed : OBJ_PROP(Z_OBJ_P(row), f->offset);
            if (Z_TYPE_P(v) < IS_NULL || Z_TYPE_P(v) > IS_STRING
                || !ZEND_TYPE_CONTAINS_CODE(f->target->type, Z_TYPE_P(v))) {
                goto decline;
            }
            if (Z_TYPE_P(v) == IS_NULL) {
                continue;
            }
            smart_str_appendc(&buf, empty ? '{' : ',');
            empty = false;
            smart_str_append(&buf, f->key);
            smart_str_appendc(&buf, ':');
            switch (Z_TYPE_P(v)) {
                case IS_LONG: smart_str_append_long(&buf, Z_LVAL_P(v)); break;
                case IS_TRUE: smart_str_appends(&buf, "true"); break;
                case IS_FALSE: smart_str_appends(&buf, "false"); break;
                default:
                    if (php_json_encode(&buf, v, VIEW_JSON_FLAGS) != SUCCESS) {
                        goto decline;
                    }
            }
        }
        if (empty) {
            smart_str_appends(&buf, "[]");
        } else {
            smart_str_appendc(&buf, '}');
        }
    } ZEND_HASH_FOREACH_END();
    if (JSON_G(error_details).code != PHP_JSON_ERROR_NONE) {
        goto decline;
    }
    smart_str_appends(&buf, "]}");
    smart_str_0(&buf);
    for (uint32_t i = 0; i < count; ++i) {
        zend_string_release(fields[i].key);
    }
    RETURN_STR(buf.s);

decline:
    JSON_G(error_details) = saved;
    smart_str_free(&buf);
    for (uint32_t i = 0; i < count; ++i) {
        zend_string_release(fields[i].key);
    }
    RETURN_NULL();
}
