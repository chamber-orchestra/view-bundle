#ifndef CHAMGER_VIEW_INTERNAL_H
#define CHAMGER_VIEW_INTERNAL_H
#include "php.h"
#include "Zend/zend_lazy_objects.h"

#if PHP_VERSION_ID < 80500 || PHP_VERSION_ID >= 80700
# error "chamger_orchestra_view requires PHP 8.5 or 8.6"
#endif

#define CHAMGER_ORCHESTRA_VIEW_MAX_FIELDS 128

/* Only request-owned class metadata and escaped field names, never rows. */
#define VIEW_PLAN_SLOTS 4
ZEND_BEGIN_MODULE_GLOBALS(chamger_orchestra_view)
    struct view_plan *plans[VIEW_PLAN_SLOTS];
    uint32_t next;
ZEND_END_MODULE_GLOBALS(chamger_orchestra_view)
ZEND_EXTERN_MODULE_GLOBALS(chamger_orchestra_view)
#define VIEW_G(v) ZEND_MODULE_GLOBALS_ACCESSOR(chamger_orchestra_view, v)

void view_release_plans(void);

static inline bool plain_object(zend_object *obj)
{
    return obj->ce->type == ZEND_USER_CLASS
        && obj->handlers == zend_get_std_object_handlers()
        && !zend_object_is_lazy(obj)
        && !obj->ce->__get && !obj->ce->__set;
}

/* Use only declared slots of regular public typed fields. Never dereference
 * the offsets of static, virtual, inherited private or hooked properties. */
static inline zend_property_info *plain_class_property(zend_class_entry *ce, zend_string *name)
{
    zend_property_info *info = zend_hash_find_ptr(&ce->properties_info, name);
    if (!info || !(info->flags & ZEND_ACC_PUBLIC)
        || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_VIRTUAL))
        || info->hooks || !ZEND_TYPE_IS_SET(info->type)
        || info->ce->type != ZEND_USER_CLASS
        || !IS_VALID_PROPERTY_OFFSET(info->offset)
        || OBJ_PROP_TO_NUM(info->offset) >= (uint32_t) ce->default_properties_count) {
        return NULL;
    }
    return info;
}

static inline zend_property_info *plain_property(zend_object *obj, zend_string *name)
{
    return plain_class_property(obj->ce, name);
}

#define VIEW_JSON_FLAGS (PHP_JSON_HEX_TAG | PHP_JSON_HEX_AMP | PHP_JSON_HEX_APOS | PHP_JSON_HEX_QUOT)

PHP_FUNCTION(chamger_orchestra_view_try_elasticsearch_page);
PHP_FUNCTION(chamger_orchestra_view_try_elasticsearch_json);
PHP_FUNCTION(chamger_orchestra_view_try_elasticsearch);
PHP_FUNCTION(chamger_orchestra_view_try_pdo);
PHP_FUNCTION(chamger_orchestra_view_try_rows);
PHP_FUNCTION(chamger_orchestra_view_try_map_chunk);
PHP_FUNCTION(chamger_orchestra_view_try_map_json);
PHP_FUNCTION(chamger_orchestra_view_try_bind_many);
PHP_FUNCTION(chamger_orchestra_view_try_normalize);
PHP_FUNCTION(chamger_orchestra_view_try_json);
#endif
