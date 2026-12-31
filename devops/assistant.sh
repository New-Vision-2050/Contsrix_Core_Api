#!/bin/bash
# Sourced by deploy.sh: gets the dashboard assistant ready for this deployment.
# Nothing here may stop a backend deploy: on any problem the assistant stays off.

ASSISTANT_DEPLOYMENTS="${ASSISTANT_DEPLOYMENTS:-dev production}"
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

    # Production starts with one company. Everywhere else it is open to all of them.
    [ "$DEPLOYMENT_ID" = production ] && ASSISTANT_COMPANIES="${ASSISTANT_COMPANIES:-vd.constrix-nv.com}"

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

# For the deploy log: is the model up, and how fast is it? The question in it is made up.
report_local_model() {
    [ "$ASSISTANT_ENABLED" = true ] || return 0
    docker ps -a --filter label=com.docker.compose.project=constrix-llm --format '{{.Names}}: {{.Status}}'
    tail -n 3 "${LLM_DIR:-/home/deployer/laravel/llm}/last-start.log" || true
    timeout 90 docker compose -p "$DOCKER_NAMESPACE" --profile assistant exec -T assistant \
        node --input-type=module -e '
            const url = process.env.LOCAL_MODEL_URL ?? "http://constrix-llm:8080";
            const answer = await fetch(`${url}/v1/chat/completions`, {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ max_tokens: 60, messages: [{ role: "user", content: "اكتب جملتين عن فوائد تنظيم المواعيد." }] }),
            }).then((response) => response.json());
            const { prompt_per_second: read, predicted_per_second: write } = answer.timings;
            console.log(`Assistant: the model reads ${read.toFixed(1)} and writes ${write.toFixed(1)} tokens a second`);
        ' 2>/dev/null || echo "Assistant: the model is not answering yet"
}
