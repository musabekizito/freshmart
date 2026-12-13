# Quick commands
## Minikube (Task 8)
minikube start && eval $(minikube docker-env) && docker build --target production -t freshmart/app:latest .
kubectl apply -f k8s/namespace.yaml
kubectl -n freshmart create configmap freshmart-initdb --from-file=database/
kubectl apply -f k8s/secret.yaml -f k8s/postgres.yaml -f k8s/app.yaml
minikube service app -n freshmart --url
## Helm (Task 9)
helm upgrade --install freshmart helm/freshmart --namespace freshmart --create-namespace --set image.tag=latest
## Zero-downtime update
helm upgrade freshmart helm/freshmart --set image.tag=<new>   # maxUnavailable: 0 keeps POS online

## Jenkins pipeline
Run Jenkins on a Linux multibranch-pipeline agent with Docker, Docker Compose, Helm, kubectl, and Semgrep installed. Configure the `freshmart-registry` Jenkins credential as a username/password pair with permission to push to GHCR, and configure `freshmart-kubeconfig` as a secret-file credential for the target cluster. Set the pipeline's `IMAGE_REPOSITORY` parameter to the GHCR path for this project (for example, `ghcr.io/your-org/freshmart`). Ensure the package is public or that the cluster can pull private GHCR images. The pipeline runs unit, integration, and SAST checks on every branch; only `main` publishes the build-tagged image and deploys it. Helm waits for a successful rollout and rolls back if it fails.
