/*
 * Optional Chamber Orchestra ViewBundle accelerator. Distributed under the
 * same MIT license as the bundle. Mapping plans expire at PHP request shutdown.
 */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#include "view_internal.h"

/* The PHP mapper resolves getters, mapping order and type conversions. We
 * preflight the complete list before writing, so false always means no work
 * was performed and PHP can process the original objects exactly once. */
PHP_FUNCTION(chamger_orchestra_view_try_bind)
{
    zend_object *target, *source;
    HashTable *names;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_OBJ(target)
        Z_PARAM_OBJ(source)
        Z_PARAM_ARRAY_HT(names)
    ZEND_PARSE_PARAMETERS_END();

    if (target == source || !plain_object(target) || !plain_object(source)
        || zend_hash_num_elements(names) > CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS) {
        RETURN_FALSE;
    }

    struct { zend_string *name; zval *value; } writes[CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS];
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

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_chamger_orchestra_view_try_bind, 0, 3, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, target, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, source, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_bind_many, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, first, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, sources, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_normalize, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_MASK(0, data, MAY_BE_OBJECT | MAY_BE_ARRAY, NULL)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_json, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_MASK(0, data, MAY_BE_OBJECT | MAY_BE_ARRAY, NULL)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_map_json, 0, 3, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, sources, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, viewClass, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_map_chunk, 0, 5, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, sources, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, viewClass, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, first, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, last, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_rows, 0, 5, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, rows, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, numeric, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, first, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, last, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_elasticsearch_page, 0, 5, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, json, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, selectors, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, limit, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, reverse, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_elasticsearch_json, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, raw, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, paths, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, indexHits, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_elasticsearch, 0, 3, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, hits, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, paths, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pdo_rows, 0, 3, IS_STRING, 1)
    ZEND_ARG_OBJ_INFO(0, statement, PDOStatement, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, maxRows, IS_LONG, 0)
ZEND_END_ARG_INFO()

static const zend_function_entry chamger_orchestra_view_functions[] = {
    PHP_FE(chamger_orchestra_view_try_elasticsearch_page, arginfo_elasticsearch_page)
    PHP_FE(chamger_orchestra_view_try_elasticsearch_json, arginfo_elasticsearch_json)
    PHP_FE(chamger_orchestra_view_try_elasticsearch, arginfo_elasticsearch)
    PHP_FE(chamger_orchestra_view_try_pdo, arginfo_pdo_rows)
    PHP_FE(chamger_orchestra_view_try_rows, arginfo_rows)
    PHP_FE(chamger_orchestra_view_try_bind, arginfo_chamger_orchestra_view_try_bind)
    PHP_FE(chamger_orchestra_view_try_bind_many, arginfo_bind_many)
    PHP_FE(chamger_orchestra_view_try_normalize, arginfo_normalize)
    PHP_FE(chamger_orchestra_view_try_json, arginfo_json)
    PHP_FE(chamger_orchestra_view_try_map_json, arginfo_map_json)
    PHP_FE(chamger_orchestra_view_try_map_chunk, arginfo_map_chunk)
    PHP_FE_END
};

ZEND_DECLARE_MODULE_GLOBALS(chamger_orchestra_view)

static PHP_RINIT_FUNCTION(chamger_orchestra_view)
{
#if defined(ZTS) && defined(COMPILE_DL_CHAMGER_ORCHESTRA_VIEW)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
    memset(VIEW_G(plans), 0, sizeof(VIEW_G(plans)));
    VIEW_G(next) = 0;
    return SUCCESS;
}

static PHP_RSHUTDOWN_FUNCTION(chamger_orchestra_view)
{
    view_release_plans();
    return SUCCESS;
}

zend_module_entry chamger_orchestra_view_module_entry = {
    STANDARD_MODULE_HEADER,
    "chamger_orchestra_view",
    chamger_orchestra_view_functions,
    NULL, NULL,
    PHP_RINIT(chamger_orchestra_view),
    PHP_RSHUTDOWN(chamger_orchestra_view),
    NULL,
    "0.6.0dev",
    PHP_MODULE_GLOBALS(chamger_orchestra_view),
    NULL, NULL, NULL,
    STANDARD_MODULE_PROPERTIES_EX
};

#ifdef COMPILE_DL_CHAMGER_ORCHESTRA_VIEW
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(chamger_orchestra_view)
#endif
