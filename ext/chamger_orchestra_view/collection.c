/* Chamber Orchestra ViewBundle, MIT license. */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "view_internal.h"

typedef struct {
    zend_string *name;
    uint32_t offset;
    zend_property_info *target;
} binding_field;

/*
 * PHP constructs the first view normally, so it resolves mapping policy and
 * constructor behavior. Only that exact inherited constructor can be elided.
 * All objects after the first are new and private to this call until success.
 */
PHP_FUNCTION(chamger_orchestra_view_try_bind_many)
{
    zend_object *first;
    HashTable *rows, *names;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_OBJ(first)
        Z_PARAM_ARRAY_HT(rows)
        Z_PARAM_ARRAY_HT(names)
    ZEND_PARSE_PARAMETERS_END();

    zend_class_entry *ce = first->ce;
    zend_function *ctor = ce->constructor;
    if (!plain_object(first) || !ctor || !ctor->common.scope
        || !zend_string_equals_literal(ctor->common.scope->name, "ChamberOrchestra\\ViewBundle\\View\\BindView")
        || ce->destructor || ce->create_object || (ce->ce_flags & ZEND_ACC_EXPLICIT_ABSTRACT_CLASS)
        || zend_hash_num_elements(rows) < 2 || !zend_hash_num_elements(names)
        || zend_hash_num_elements(names) > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS) {
        RETURN_NULL();
    }

    zval *head = NULL;
    /* Numeric buckets may contain holes. Get the first live value instead. */
    ZEND_HASH_FOREACH_VAL(rows, head) {
        break;
    } ZEND_HASH_FOREACH_END();
    if (!head || Z_TYPE_P(head) != IS_OBJECT || !plain_object(Z_OBJ_P(head))) {
        RETURN_NULL();
    }
    zend_object *source = Z_OBJ_P(head);
    binding_field fields[CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS];
    uint32_t count = 0;
    zval *field;
    ZEND_HASH_FOREACH_VAL(names, field) {
        if (Z_TYPE_P(field) != IS_STRING) {
            RETURN_NULL();
        }
        zend_string *name = Z_STR_P(field);
        zend_property_info *dst = plain_property(first, name);
        zend_property_info *src = plain_property(source, name);
        if (!src || !dst || (dst->flags & (ZEND_ACC_READONLY | ZEND_ACC_PRIVATE_SET | ZEND_ACC_PROTECTED_SET))) {
            RETURN_NULL();
        }
        /* Respect non-null initializers, independent of the first row's values. */
        zval *initial = &ce->default_properties_table[OBJ_PROP_TO_NUM(dst->offset)];
        if (Z_TYPE_P(initial) == IS_CONSTANT_AST || Z_ISREF_P(initial)) {
            RETURN_NULL();
        }
        if (Z_TYPE_P(initial) == IS_NULL || Z_ISUNDEF_P(initial)) {
            fields[count++] = (binding_field){name, src->offset, dst};
        }
    } ZEND_HASH_FOREACH_END();

    array_init_size(return_value, zend_hash_num_elements(rows));
    GC_ADDREF(first);
    add_next_index_object(return_value, first);
    bool skip_first = true;
    zval *row;
    ZEND_HASH_FOREACH_VAL(rows, row) {
        if (skip_first) {
            skip_first = false;
            continue;
        }
        if (Z_TYPE_P(row) != IS_OBJECT || Z_OBJCE_P(row) != source->ce || !plain_object(Z_OBJ_P(row))) {
            goto decline;
        }
        zval target;
        if (object_init_ex(&target, ce) == FAILURE) {
            goto decline;
        }
        add_next_index_zval(return_value, &target);
        for (uint32_t i = 0; i < count; ++i) {
            zval *value = OBJ_PROP(Z_OBJ_P(row), fields[i].offset);
            if (Z_TYPE_P(value) < IS_NULL || Z_TYPE_P(value) > IS_ARRAY
                || !ZEND_TYPE_CONTAINS_CODE(fields[i].target->type, Z_TYPE_P(value))) {
                goto decline;
            }
            zend_std_write_property(Z_OBJ(target), fields[i].name, value, NULL);
            if (UNEXPECTED(EG(exception))) {
                goto decline;
            }
        }
    } ZEND_HASH_FOREACH_END();
    return;

decline:
    zval_ptr_dtor(return_value);
    RETURN_NULL();
}
