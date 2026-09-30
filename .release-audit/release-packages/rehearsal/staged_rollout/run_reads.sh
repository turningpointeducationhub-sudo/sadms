#!/bin/bash
# inside the php8.2 container: run every endpoint in /tmp/rollout/endpoints.txt against tree $1 and db $2, writing /tmp/rollout/reads_$1/NN.json
tree=$1; db=$2; out=/tmp/rollout/reads_$tree; rm -rf $out; mkdir -p $out; n=0
while IFS='|' read -r method path qs role user; do n=$((n+1)); SRC_ROOT=/tmp/rollout/tree_$tree DB_NAME=$db php /rs/read_endpoint.php "$method" "$path" "$qs" "$role" "$user" > $out/$(printf %03d $n).json 2>$out/$(printf %03d $n).err; done < /tmp/rollout/endpoints.txt
echo "$tree: $n endpoints"
