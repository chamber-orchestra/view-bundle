/*
 * Optional Chamber Orchestra ViewBundle accelerator. Distributed under the
 * same MIT license as the bundle. No request-specific state is retained.
 */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#include "php.h"
#include "Zend/zend_lazy_objects.h"

#if PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700
# error "chamber_view currently targets the PHP 8.6 Zend API"
#endif

#define CHAMBER_VIEW_MAX_FIELDS 128

static bool plain_object(zend_object *obj)
{
    return obj->ce->type == ZEND_USER_CLASS
        && obj->handlers == zend_get_std_object_handlers()
        && !zend_object_is_lazy(obj)
        && !obj->ce->__get && !obj->ce->__set;
}

/* Use only declared slots of regular public typed fields. Never dereference
 * the offsets of static, virtual, inherited private or hooked properties. */
static zend_property_info *plain_property(zend_object *obj, zend_string *name)
{
    zend_property_info *info = zend_hash_find_ptr(&obj->ce->properties_info, name);
    if (!info || !(info->flags & ZEND_ACC_PUBLIC)
        || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_VIRTUAL))
        || info->hooks || !ZEND_TYPE_IS_SET(info->type)
        || info->ce->type != ZEND_USER_CLASS
        || !IS_VALID_PROPERTY_OFFSET(info->offset)
        || OBJ_PROP_TO_NUM(info->offset) >= (uint32_t) obj->ce->default_properties_count) {
        return NULL;
    }
    return info;
}

/* The PHP mapper resolves getters, mapping order and type conversions. We
 * preflight the complete list before writing, so false always means no work
 * was performed and PHP can process the original objects exactly once. */
PHP_FUNCTION(chamber_view_try_bind)
{
    zend_object *target, *source;
    HashTable *names;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_OBJ(target)
        Z_PARAM_OBJ(source)
        Z_PARAM_ARRAY_HT(names)
    ZEND_PARSE_PARAMETERS_END();

    if (target == source || !plain_object(target) || !plain_object(source)
        || zend_hash_num_elements(names) > CHAMBER_VIEW_MAX_FIELDS) {
        RETURN_FALSE;
    }

    struct { zend_string *name; zval *value; } writes[CHAMBER_VIEW_MAX_FIELDS];
    uint32_t count = 0;
    zval *field;
    ZEND_HASH_FOREACH_VAL(names, field) {
        if (Z_TYPE_P(field) != IS_STRING) {
            RETURN_FALSE;
        }
        zend_string *name = Z_STR_P(field);
        zend_property_info *dst = plain_property(target, name);
        zend_property_info *src = plain_property(source, name);
        if (!dst || !src || (dst->flags & (ZEND_ACC_READONLY | ZEND_ACC_PRIVATE_SET | ZEND_ACC_PROTECTED_SET))) {
            RETURN_FALSE;
        }

        zval *slot = OBJ_PROP(target, dst->offset);
        if (Z_ISREF_P(slot)) {
            RETURN_FALSE;
        }
        if (Z_TYPE_P(slot) != IS_NULL && !Z_ISUNDEF_P(slot)) {
            continue;
        }
        zval *value = OBJ_PROP(source, src->offset);
        /* Accept only null, bool, int, float, string and array, with no type
         * coercion. Objects, references and uninitialized fields go to PHP. */
        if (Z_TYPE_P(value) < IS_NULL || Z_TYPE_P(value) > IS_ARRAY
            || !ZEND_TYPE_CONTAINS_CODE(dst->type, Z_TYPE_P(value))) {
            RETURN_FALSE;
        }
        writes[count].name = name;
        writes[count].value = value;
        ++count;
    } ZEND_HASH_FOREACH_END();

    for (uint32_t i = 0; i < count; ++i) {
        /* Let Zend own initialization, type enforcement and refcounts. */
        zend_std_write_property(target, writes[i].name, writes[i].value, NULL);
        if (UNEXPECTED(EG(exception))) {
            RETURN_THROWS();
        }
    }
    RETURN_TRUE;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_chamber_view_try_bind, 0, 3, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, target, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, source, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

static const zend_function_entry chamber_view_functions[] = {
    PHP_FE(chamber_view_try_bind, arginfo_chamber_view_try_bind)
    PHP_FE_END
};

zend_module_entry chamber_view_module_entry = {
    STANDARD_MODULE_HEADER,
    "chamber_view",
    chamber_view_functions,
    NULL, NULL, NULL, NULL, NULL,
    "0.1.0",
    STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_CHAMBER_VIEW
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(chamber_view)
#endif
