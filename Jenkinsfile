pipeline {
    agent any

    options {
        skipDefaultCheckout(true)
        disableConcurrentBuilds()
    }

    environment {
        APP_NAME = 'ubmager'
    }

    stages {
        stage('Checkout') {
            steps {
                checkout scm
            }
        }

        stage('Prepare Env') {
            steps {
                withCredentials([
                    file(credentialsId: 'ubmager-env-dev', variable: 'DOTENV_FILE')
                ]) {
                    sh '''
                        set -eu
                        [ -s "$DOTENV_FILE" ] || { echo "ERROR: credential .env kosong atau tidak ada"; exit 1; }
                        install -m 600 "$DOTENV_FILE" .env
                    '''
                }
            }
        }

        stage('Build Image') {
            steps {
                sh 'docker compose -p "$APP_NAME" build'
            }
        }

        stage('Deploy') {
            steps {
                sh '''
                    set -eu
                    docker compose -p "$APP_NAME" up -d --remove-orphans
                    docker compose -p "$APP_NAME" ps
                    docker image prune -f
                '''
            }
        }
    }

    post {
        always {
            cleanWs(deleteDirs: true, notFailBuild: true)
        }
        success {
            echo 'Pipeline berhasil!'
        }
        failure {
            echo 'Pipeline GAGAL!'
        }
    }
}
