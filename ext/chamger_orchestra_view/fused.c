/* Chamber Orchestra ViewBundle, MIT license. */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "view_json.h"

typedef struct {
    uint32_t offset;
    zend_property_info *target;
    zval *fixed;
    zend_string *key;
} mapped_field;

typedef struct view_plan {
    zend_class_entry *source;
    zend_class_entry *target;
    uint32_t count;
    mapped_field fields[];
} view_plan;

static void free_plan(view_plan *plan)
{
    if (plan) {
        for (uint32_t i = 0; i < plan->count; ++i) {
            zend_string_release(plan->fields[i].key);
        }
        efree(plan);
    }
}

void view_release_plans(void)
{
    for (uint32_t i = 0; i < VIEW_PLAN_SLOTS; ++i) {
        free_plan(VIEW_G(plans)[i]);
        VIEW_G(plans)[i] = NULL;
    }
}

/* The input list can be changed in place. Match the complete ordered list,
 * not the address of the HashTable or a hash of its contents. */
static mapped_field *find_plan(zend_class_entry *src, zend_class_entry *dst, HashTable *names)
{
    view_plan **plans = VIEW_G(plans);
    for (uint32_t i = 0; i < VIEW_PLAN_SLOTS; ++i) {
        view_plan *p = plans[i];
        if (!p || p->source != src || p->target != dst || p->count != zend_hash_num_elements(names)) {
            continue;
        }
        uint32_t j = 0;
        zval *name;
        ZEND_HASH_FOREACH_VAL(names, name) {
            if (Z_TYPE_P(name) != IS_STRING || !zend_string_equals(p->fields[j].target->name, Z_STR_P(name))) {
                break;
            }
            ++j;
        } ZEND_HASH_FOREACH_END();
        if (j == p->count) {
            return p->fields;
        }
    }
    return NULL;
}

/* Transfer ownership of the encoded keys only after successful output.
 * The caller bounds count to 128 and total encoded key length to 4096. */
static void save_plan(zend_class_entry *src, zend_class_entry *dst, mapped_field *fields, uint32_t count)
{
    view_plan *p = safe_emalloc(count, sizeof(mapped_field), sizeof(view_plan));
    p->source = src;
    p->target = dst;
    p->count = count;
    memcpy(p->fields, fields, count * sizeof(mapped_field));
    view_plan **slot = &VIEW_G(plans)[VIEW_G(next)];
    free_plan(*slot);
    *slot = p;
    VIEW_G(next) = (VIEW_G(next) + 1) % VIEW_PLAN_SLOTS;
}

/* The bundle supplies the exact ordered intersection of the metadata and
 * the binding plan. Reject any shape requiring userland code or coercion. */
static void map_json(INTERNAL_FUNCTION_PARAMETERS, bool fragment)
{
    HashTable *rows, *names;
    zend_string *class_name;
    bool open = true, close = true;
    ZEND_PARSE_PARAMETERS_START(3, 5)
        Z_PARAM_ARRAY_HT(rows)
        Z_PARAM_STR(class_name)
        Z_PARAM_ARRAY_HT(names)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(open)
        Z_PARAM_BOOL(close)
    ZEND_PARSE_PARAMETERS_END();

    if (ZEND_NUM_ARGS() != (fragment ? 5 : 3)) {
        zend_wrong_parameters_count_error(fragment ? 5 : 3, fragment ? 5 : 3);
        RETURN_THROWS();
    }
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

    mapped_field local[CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS];
    mapped_field *fields = find_plan(Z_OBJCE_P(head), ce, names);
    size_t encoded_bytes = 0;
    uint32_t count = 0;
    php_json_error_details saved = JSON_G(error_details);
    php_json_error_details_clear(&JSON_G(error_details));
    smart_str buf = {0};
    if (fields) {
        count = zend_hash_num_elements(names);
    } else {
        fields = local;
        uint64_t seen[2] = {0};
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
            uint32_t index = OBJ_PROP_TO_NUM(dst->offset);
            if (index < 128) {
                uint64_t mask = UINT64_C(1) << (index % 64);
                if (seen[index / 64] & mask) {
                    goto decline;
                }
                seen[index / 64] |= mask;
            } else {
                for (uint32_t i = 0; i < count; ++i) {
                    if (fields[i].target == dst) {
                        goto decline;
                    }
                }
            }
            zval *initial = &ce->default_properties_table[OBJ_PROP_TO_NUM(dst->offset)];
            zend_string *key = php_json_encode_string(ZSTR_VAL(name), ZSTR_LEN(name), VIEW_JSON_FLAGS);
            if (!key) {
                goto decline;
            }
            encoded_bytes += ZSTR_LEN(key);
            fields[count++] = (mapped_field){src->offset, dst,
                Z_TYPE_P(initial) <= IS_NULL ? NULL : initial, key};
        } ZEND_HASH_FOREACH_END();
    }

    if (open) {
        smart_str_appends(&buf, "{\"data\":[");
    } else {
        smart_str_appendc(&buf, ',');
    }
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
            view_append_key(&buf, f->key, empty);
            empty = false;
            if (!view_append_scalar(&buf, v)) {
                goto decline;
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
    if (close) {
        smart_str_appends(&buf, "]}");
    }
    smart_str_0(&buf);
    if (fields == local) {
        if (encoded_bytes <= 4096) {
            save_plan(Z_OBJCE_P(head), ce, local, count);
        } else {
            for (uint32_t i = 0; i < count; ++i) {
                zend_string_release(local[i].key);
            }
        }
    }
    RETURN_STR(buf.s);

decline:
    JSON_G(error_details) = saved;
    smart_str_free(&buf);
    if (fields == local) {
        for (uint32_t i = 0; i < count; ++i) {
            zend_string_release(local[i].key);
        }
    }
    RETURN_NULL();
}

PHP_FUNCTION(chamger_orchestra_view_try_map_json)
{
    map_json(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

PHP_FUNCTION(chamger_orchestra_view_try_map_chunk)
{
    map_json(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}
