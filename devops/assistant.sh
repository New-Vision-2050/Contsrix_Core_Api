#!/bin/bash
# Sourced by deploy.sh: gets the dashboard assistant ready for this deployment.
# Nothing here may stop a backend deploy: on any problem the assistant stays off.

ASSISTANT_DEPLOYMENTS="${ASSISTANT_DEPLOYMENTS:-dev}"
ASSISTANT_ENABLED=false

prepare_assistant() {
    # The compose file names this network, so it must exist even where the assistant is off.
    docker network inspect constrix_llm >/dev/null 2>&1 \
        || docker network create --internal constrix_llm >/dev/null || return 0

    case " $ASSISTANT_DEPLOYMENTS " in
        *" $DEPLOYMENT_ID "*) ;;
        *) echo "Assistant: off for $DEPLOYMENT_ID"; return 0 ;;
    esac
    [ -n "$ASSISTANT_IMAGE" ] || { echo "Assistant: no image"; return 0; }

    # A new secret for every deploy. The deploy log is public: never print it.
    { set +x; } 2>/dev/null
    ASSISTANT_SERVICE_SECRET=$(openssl rand -hex 32)
    export ASSISTANT_SERVICE_SECRET ASSISTANT_IMAGE
    cat >> "$1" <<EOF
ASSISTANT_ENABLED=true
ASSISTANT_COMPANIES="${ASSISTANT_COMPANIES:-*}"
ASSISTANT_PROVIDER="${ASSISTANT_PROVIDER:-local}"
ASSISTANT_SERVICE_SECRET="${ASSISTANT_SERVICE_SECRET}"
EOF
    set -x
    ASSISTANT_ENABLED=true
}

# The model is shared by every deployment and is only touched when its version changes. The first
# download takes minutes, so it goes on in the background and the deploy does not wait for it.
start_local_model() {
    [ "$ASSISTANT_ENABLED" = true ] || return 0
    local dir="${LLM_DIR:-/home/deployer/laravel/llm}"
    # The workflow deletes the code folder after the deploy.
    mkdir -p "$dir" && cp llm/docker-compose.yml llm/model.env "$dir/" || return 0
    nohup docker compose --env-file "$dir/model.env" -f "$dir/docker-compose.yml" up -d \
        >"$dir/last-start.log" 2>&1 </dev/null 9>&- &
    echo "Assistant: starting the local model in the background"
}
