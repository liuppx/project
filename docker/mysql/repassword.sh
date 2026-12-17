#!/bin/sh
#
# 重置用户密码脚本
#
# 使用方法:
#   ./repassword.sh <账号标识符> [自定义密码]
#
# 参数说明:
#   <账号标识符>: 必填，指定用户 ID 或邮箱地址
#   [自定义密码]: 可选，指定要设置的新密码。不提供时会自动生成随机密码
#
# 使用示例:
#   ./repassword.sh 123                 # 重置ID=123的用户密码(随机生成)
#   ./repassword.sh user@example.com    # 重置邮箱为user@example.com的用户密码(随机生成)
#   ./repassword.sh 123 newpass         # 重置ID=123的用户密码为"newpass"
#   ./repassword.sh user@example.com newpass  # 重置邮箱为user@example.com的用户密码为"newpass"
#

if [ -z "${1:-}" ]; then
    echo "请明确指定要重置密码的成员 ID 或邮箱。" >&2
    exit 1
fi
account_identifier=$1
custom_password=$2

mysql_cmd() {
    if [ -n "${MYSQL_CONTAINER:-}" ]; then
        docker exec -i \
            -e MYSQL_PWD="$MYSQL_PASSWORD" \
            "$MYSQL_CONTAINER" \
            mysql -h "${MYSQL_HOST:-127.0.0.1}" -P "${MYSQL_PORT:-3306}" \
            -u"$MYSQL_USER" "$MYSQL_DATABASE" "$@"
    else
        MYSQL_PWD="$MYSQL_PASSWORD" mysql -h "${MYSQL_HOST:-127.0.0.1}" -P "${MYSQL_PORT:-3306}" \
            -u"$MYSQL_USER" "$MYSQL_DATABASE" "$@"
    fi
}

if [ -t 1 ]; then
    GreenBG="$(printf '\\033[42;37m')"
    RedBG="$(printf '\\033[41;37m')"
    Font="$(printf '\\033[0m')"
else
    GreenBG=""
    RedBG=""
    Font=""
fi

# 生成随机密码
new_encrypt=$(date +%s%N | md5sum | awk '{print $1}' | cut -c 1-6)
if [ -z "$custom_password" ]; then
    new_password=$(date +%s%N | md5sum | awk '{print $1}' | cut -c 1-16)
else
    new_password=$custom_password
fi
# Keep password reset compatible with the open-source runtime:
# OpenSourceDooRuntime::md5s() hashes "password:encrypt" directly.
md5_password=$(printf '%s:%s' "$new_password" "$new_encrypt" | md5sum | awk '{print $1}')

identifier_value=$account_identifier
case "$account_identifier" in
    *[!0-9]*)
        where_field="email"
        identifier_type="邮箱"
        ;;
    *)
        where_field="userid"
        identifier_type="ID"
        ;;
esac

# 构建 WHERE 条件（为邮箱添加引号）
if [ "$where_field" = "email" ]; then
    where_condition="where $where_field='$identifier_value'"
else
    where_condition="where $where_field=$identifier_value"
fi

# 查询用户信息
content=$(echo "select userid,email from ${MYSQL_PREFIX}users $where_condition;" | mysql_cmd)

# 提取用户ID和邮箱
user_id=$(echo "$content" | sed -n '2p' | awk '{print $1}')
account=$(echo "$content" | sed -n '2p' | awk '{print $2}')

if [ -z "$account" ]; then
    echo "${RedBG}错误：${identifier_type} '${identifier_value}' 的账号不存在！${Font}"
    exit 1
fi

# 更新密码
mysql_cmd <<EOF
update ${MYSQL_PREFIX}users set encrypt='${new_encrypt}',password='${md5_password}' $where_condition;
EOF

# 只在 identifier_type="ID" 时才输出ID
if [ "$identifier_type" = "ID" ]; then
    echo "ID: ${GreenBG}${user_id}${Font}"
fi

# 输出邮箱和密码
echo "邮箱: ${GreenBG}${account}${Font}"
echo "密码: ${GreenBG}${new_password}${Font}"
